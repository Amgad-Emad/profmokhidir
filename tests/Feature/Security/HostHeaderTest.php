<?php

namespace Tests\Feature\Security;

use App\Constants\AdminNavigation;
use App\Constants\Seo;
use App\Livewire\Admin\Publications\Index as PublicationIndex;
use App\Models\User;
use App\Services\LocaleService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Absolute links never come from the request's Host header (pen test: password-reset
 * poisoning, and Host reflected into canonical, Open Graph, hreflang and redirect URLs).
 * Every link is built from APP_URL, and outside local and tests a request for any other
 * host is refused.
 */
class HostHeaderTest extends TestCase
{
    use RefreshDatabase;

    private const string FORGED = 'http://evil.example';

    protected function tearDown(): void
    {
        // Trusted host patterns are static on the request class; leave none for the next test.
        Request::setTrustedHosts([]);

        parent::tearDown();
    }

    private function appUrl(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    #[Test]
    public function a_password_reset_requested_with_a_forged_host_links_to_the_site(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'reset@example.test']);

        $this->post(self::FORGED.'/forgot-password', ['email' => $user->email])->assertRedirect();

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
            $url = $notification->toMail($user)->actionUrl;

            $this->assertStringStartsWith($this->appUrl().'/reset-password/', $url);
            $this->assertStringNotContainsString('evil.example', $url);

            return true;
        });
    }

    #[Test]
    public function a_verification_email_requested_with_a_forged_host_links_to_the_site_and_the_link_works(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->post(self::FORGED.'/email/verification-notification')->assertRedirect();

        $url = null;
        Notification::assertSentTo($user, VerifyEmail::class, function (VerifyEmail $notification) use ($user, &$url): bool {
            $url = $notification->toMail($user)->actionUrl;

            return true;
        });

        $this->assertStringStartsWith($this->appUrl().'/email/verify/', $url);
        $this->assertStringNotContainsString('evil.example', $url);

        // The signed link still validates on the site's own address.
        $this->actingAs($user)->get($url)->assertRedirect();
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    #[Test]
    public function the_home_page_canonical_open_graph_and_hreflang_links_ignore_a_forged_host(): void
    {
        $html = $this->get(self::FORGED.'/')->assertOk()->getContent();
        app()->setLocale('en');

        $this->assertStringNotContainsString('evil.example', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.$this->appUrl().'">', $html);
        $this->assertStringContainsString('<meta property="og:url" content="'.$this->appUrl().'">', $html);
        $this->assertStringContainsString('<link rel="alternate" hreflang="en" href="'.$this->appUrl().'">', $html);
        $this->assertStringContainsString('<link rel="alternate" hreflang="ar" href="'.$this->appUrl().'/ar">', $html);
    }

    #[Test]
    public function the_sitemaps_and_redirects_ignore_a_forged_host(): void
    {
        foreach ([Seo::SITEMAP_PATH, '/sitemaps/en.xml', '/sitemaps/ar.xml'] as $path) {
            $xml = $this->get(self::FORGED.$path)->assertOk()->getContent();

            $this->assertStringNotContainsString('evil.example', $xml, $path);
            preg_match_all('~<loc>([^<]+)</loc>~', $xml, $matches);
            $this->assertNotEmpty($matches[1], $path);

            foreach ($matches[1] as $location) {
                $this->assertStringStartsWith($this->appUrl(), $location, $path);
            }
        }

        $location = $this->get(self::FORGED.'/language/ar')->assertRedirect()->headers->get('Location');
        app()->setLocale('en');
        $this->assertStringStartsWith($this->appUrl().'/', $location);
    }

    #[Test]
    public function the_trust_hosts_middleware_is_global_and_trusts_only_the_app_url_host(): void
    {
        $this->assertContains(TrustHosts::class, app(Kernel::class)->getGlobalMiddleware());

        $host = (string) parse_url($this->appUrl(), PHP_URL_HOST);
        $patterns = app(TrustHosts::class)->hosts();
        $this->assertSame(['^'.preg_quote($host, '/').'$'], $patterns);

        // Exactly the APP_URL host: no subdomain (www is redirected by .htaccess before Laravel).
        $this->assertMatchesRegularExpression('~'.$patterns[0].'~', $host);
        $this->assertDoesNotMatchRegularExpression('~'.$patterns[0].'~', 'www.'.$host);
        $this->assertDoesNotMatchRegularExpression('~'.$patterns[0].'~', 'foo.'.$host);
        $this->assertDoesNotMatchRegularExpression('~'.$patterns[0].'~', 'evil.example');
        $this->assertDoesNotMatchRegularExpression('~'.$patterns[0].'~', $host.'.evil.example');
    }

    #[Test]
    public function with_no_host_in_app_url_no_pattern_is_set(): void
    {
        config(['app.url' => '']);

        $this->assertSame([], app(TrustHosts::class)->hosts());
    }

    #[Test]
    public function in_production_a_request_for_another_host_or_a_subdomain_is_refused(): void
    {
        $host = (string) parse_url($this->appUrl(), PHP_URL_HOST);

        // Laravel skips the check in tests; act as production for these requests only.
        $this->app['env'] = 'production';

        try {
            $this->get(self::FORGED.'/')->assertStatus(400);
            $this->post(self::FORGED.'/forgot-password', ['email' => 'nobody@example.test'])->assertStatus(400);
            $this->get('https://foo.'.$host.'/')->assertStatus(400);
            $this->get('https://'.$host.'/')->assertOk();
            $this->get('/')->assertOk();
        } finally {
            $this->app['env'] = 'testing';
            app()->setLocale('en');
        }
    }

    #[Test]
    public function the_language_switch_fallback_is_built_on_the_site_address(): void
    {
        // A page with no twin route keeps its own address, on APP_URL rather than the request's host.
        $request = Request::create(self::FORGED.'/login?next=1');

        $this->assertSame($this->appUrl().'/login?next=1', app(LocaleService::class)->alternateUrl($request, 'ar'));
    }

    #[Test]
    public function a_remembered_admin_list_view_redirects_on_the_site_address(): void
    {
        $editor = User::factory()->editor()->create();
        $route = route(AdminNavigation::routeFor(AdminNavigation::PUBLICATIONS));

        Livewire::actingAs($editor)->test(PublicationIndex::class)->call('applyView', 'drafts');

        $location = $this->actingAs($editor)->get(self::FORGED.parse_url($route, PHP_URL_PATH))->assertRedirect()->headers->get('Location');
        app()->setLocale('en');

        $this->assertStringStartsWith($route.'?', $location);
        $this->assertStringNotContainsString('evil.example', $location);
    }
}
