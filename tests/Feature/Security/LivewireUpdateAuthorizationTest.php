<?php

namespace Tests\Feature\Security;

use App\Constants\AdminNavigation;
use App\Constants\SettingKeys;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureCommunityMember;
use App\Livewire\Admin\Community\Applications as CommunityApplications;
use App\Livewire\Admin\Community\Reports as ChatReports;
use App\Livewire\Admin\Publications\Index as PublicationIndex;
use App\Livewire\Admin\Settings\Appearance;
use App\Livewire\Admin\Settings\SiteSettings;
use App\Livewire\Admin\Tributes\Moderate as TributeModeration;
use App\Livewire\Admin\Users\Index as UserIndex;
use App\Models\ChatChannel;
use App\Models\ChatMessage;
use App\Models\ChatReport;
use App\Models\ColourTheme;
use App\Models\User;
use App\Services\SettingService;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Tests\TestCase;

/**
 * Pen test finding 2: an admin screen's signed snapshot replayed to the Livewire update endpoint
 * by someone the page itself refuses. The route's role, permission and verified middleware are
 * persistent (AppServiceProvider) and each screen checks its policy again on every update
 * (AuthorizesScreen), so the replay is refused and renders nothing.
 */
class LivewireUpdateAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const string SECRET_EMAIL = 'replay-secret-person@example.test';

    private const string SECRET_APPLICANT = 'replay-secret-applicant@example.test';

    private const string SECRET_REPORT = 'Replay secret reported message';

    private const string SECRET_SETTING = 'replay-secret-notify@example.test';

    private const string SECRET_THEME = 'Replay secret theme';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();

        User::factory()->member()->create(['email' => self::SECRET_EMAIL]);
        User::factory()->applicant()->create(['email' => self::SECRET_APPLICANT]);
        $message = ChatMessage::factory()->for(ChatChannel::factory()->general(), 'channel')->for(User::factory()->member()->create(), 'user')->create(['body' => self::SECRET_REPORT]);
        ChatReport::factory()->for($message, 'message')->for(User::factory()->member()->create(), 'reporter')->create(['reason' => 'Advertising']);
        app(SettingService::class)->update([SettingKeys::NOTIFICATION_EMAIL => self::SECRET_SETTING]);
        ColourTheme::factory()->create(['name' => self::SECRET_THEME]);
    }

    /**
     * Screen => [navigation key, Livewire component name, text only that screen shows].
     *
     * @return array<string, array{string, string, string}>
     */
    public static function adminOnlyScreens(): array
    {
        return [
            'users' => [AdminNavigation::USERS, 'admin.users', self::SECRET_EMAIL],
            'site settings' => [AdminNavigation::SITE_SETTINGS, 'admin.settings.site-settings', self::SECRET_SETTING],
            'appearance' => [AdminNavigation::APPEARANCE, 'admin.settings.appearance', self::SECRET_THEME],
            'community applications' => [AdminNavigation::APPLICATIONS, 'admin.community.applications', self::SECRET_APPLICANT],
            'community members' => [AdminNavigation::MEMBERS, 'admin.community.applications', self::SECRET_EMAIL],
            'chat reports' => [AdminNavigation::CHAT_REPORTS, 'admin.community.reports', self::SECRET_REPORT],
        ];
    }

    #[Test]
    #[DataProvider('adminOnlyScreens')]
    public function a_replayed_admin_snapshot_renders_only_for_the_admin(string $screen, string $component, string $secret): void
    {
        $snapshot = $this->snapshotOf($screen, $component);

        // The admin's own update still works and carries the screen's data.
        $this->replay($this->admin, $snapshot)->assertOk()->assertSee($secret, false);

        // Staff without the screen's permission, and an approved community member: refused, nothing rendered.
        foreach (['editor' => User::factory()->editor()->create(), 'member' => User::factory()->member()->create()] as $who => $user) {
            $response = $this->replay($user, $snapshot);

            $response->assertForbidden();
            $this->assertStringNotContainsString($secret, (string) $response->getContent(), $who.' saw '.$screen);
            $this->assertArrayNotHasKey('components', (array) $response->json(), $who.' got a component back');
        }
    }

    #[Test]
    #[DataProvider('adminOnlyScreens')]
    public function a_property_update_or_a_refresh_is_refused_too(string $screen, string $component, string $secret): void
    {
        $snapshot = $this->snapshotOf($screen, $component);
        $editor = User::factory()->editor()->create();
        $search = array_key_exists('search', json_decode($snapshot, true)['data']) ? ['search' => 'replay'] : [];

        $this->replay($editor, $snapshot, $search)->assertForbidden();
        $this->replay($editor, $snapshot, [], [['path' => '', 'method' => '$refresh', 'params' => []]])->assertForbidden();
    }

    #[Test]
    public function an_admin_whose_email_is_not_verified_cannot_drive_an_admin_screen(): void
    {
        $snapshot = $this->snapshotOf(AdminNavigation::USERS, 'admin.users');

        $response = $this->replay(User::factory()->admin()->unverified()->create(), $snapshot);

        $response->assertForbidden();
        $this->assertStringNotContainsString(self::SECRET_EMAIL, (string) $response->getContent());
    }

    /**
     * The second line on its own (Livewire's test client applies no route middleware): each
     * screen checks its policy again when it is updated, not only when it opens.
     */
    #[Test]
    public function each_admin_screen_checks_its_own_policy_on_every_update(): void
    {
        $editor = User::factory()->editor()->create();
        $member = User::factory()->member()->create();

        foreach ([UserIndex::class, SiteSettings::class, Appearance::class, CommunityApplications::class, ChatReports::class] as $screen) {
            $component = Livewire::actingAs($this->admin)->test($screen)->assertOk();

            $this->actingAs($editor);
            $component->call('$refresh')->assertForbidden();
        }

        foreach ([TributeModeration::class, PublicationIndex::class] as $screen) {
            $component = Livewire::actingAs($editor)->test($screen)->assertOk();

            $this->actingAs($member);
            $component->call('$refresh')->assertForbidden();
        }
    }

    #[Test]
    public function a_staff_screen_snapshot_is_refused_to_community_members(): void
    {
        // Editors may moderate tributes and edit content; members may not.
        foreach ([[AdminNavigation::TRIBUTES, 'admin.tributes.moderate'], [AdminNavigation::PUBLICATIONS, 'admin.publications']] as [$screen, $component]) {
            $snapshot = $this->snapshotOf($screen, $component);

            $this->replay(User::factory()->editor()->create(), $snapshot)->assertOk();
            $this->replay(User::factory()->member()->create(), $snapshot)->assertForbidden();
        }
    }

    #[Test]
    public function the_guarding_route_middleware_is_persistent_for_livewire_updates(): void
    {
        foreach ([
            RoleMiddleware::class,
            PermissionMiddleware::class,
            RoleOrPermissionMiddleware::class,
            EnsureEmailIsVerified::class,
            EnsureCommunityMember::class,
            EnsureAccountIsActive::class,
        ] as $middleware) {
            $this->assertContains($middleware, Livewire::getPersistentMiddleware());
        }
    }

    /**
     * The admin opens the screen; its component's signed snapshot is taken from the page.
     */
    private function snapshotOf(string $screen, string $component): string
    {
        $page = $this->actingAs($this->admin)->get(route(AdminNavigation::routeFor($screen)))->assertOk();
        app()->setLocale('en');

        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $matches);

        foreach ($matches[1] as $encoded) {
            $snapshot = html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5);

            if ((json_decode($snapshot, true)['memo']['name'] ?? null) === $component) {
                return $snapshot;
            }
        }

        $this->fail('No '.$component.' snapshot on the '.$screen.' screen; found: '.implode(', ', array_map(fn (string $encoded) => json_decode(html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5), true)['memo']['name'] ?? '?', $matches[1])));
    }

    /**
     * POST the snapshot to the Livewire update endpoint as $user, as the Livewire script does.
     *
     * @param  array<string, mixed>  $updates
     * @param  list<array<string, mixed>>  $calls
     */
    private function replay(User $user, string $snapshot, array $updates = [], array $calls = []): TestResponse
    {
        $response = $this->actingAs($user)
            ->withHeaders(['X-Livewire' => '1'])
            ->postJson(app(HandleRequests::class)->getUpdateUri(), [
                'components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => $calls]],
            ]);

        // Each real request starts a fresh application; here the next request shares this one,
        // and Livewire would skip the persistent middleware for a route it has just applied them to.
        Livewire::flushState();
        app()->setLocale('en');

        return $response;
    }
}
