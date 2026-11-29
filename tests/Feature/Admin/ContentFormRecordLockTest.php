<?php

namespace Tests\Feature\Admin;

use App\Constants\ContentStatus;
use App\Livewire\Admin\Awards\Form as AwardForm;
use App\Models\Award;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Pen test info item: the shared content form's record id is set by the server only, and every
 * save checks the policy again (create for a new record, update for an existing one), as the
 * page editor does.
 */
class ContentFormRecordLockTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    private Award $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->editor = User::factory()->editor()->create();
        $this->other = Award::factory()->draft()->create(['name' => 'Untouched award']);
    }

    #[Test]
    public function the_browser_cannot_point_a_create_form_at_an_existing_record(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->editor)->test(AwardForm::class)
            ->set('recordId', $this->other->getKey());
    }

    #[Test]
    public function a_tampered_record_id_in_an_update_request_saves_nothing(): void
    {
        $page = $this->actingAs($this->editor)->get(route('admin.content.awards.create'))->assertOk();
        app()->setLocale('en');

        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $matches);
        $snapshot = collect($matches[1])
            ->map(fn (string $encoded) => html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5))
            ->first(fn (string $snapshot) => array_key_exists('recordId', json_decode($snapshot, true)['data'] ?? []));
        $this->assertNotNull($snapshot, 'The create form has a snapshot with its record id.');

        $response = $this->withHeaders(['X-Livewire' => '1'])
            ->postJson(app(HandleRequests::class)->getUpdateUri(), [
                'components' => [[
                    'snapshot' => $snapshot,
                    'updates' => ['recordId' => $this->other->getKey(), 'form.name' => 'Hijacked award'],
                    'calls' => [['path' => '', 'method' => 'save', 'params' => []]],
                ]],
            ]);
        Livewire::flushState();
        app()->setLocale('en');

        $this->assertNotSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('Hijacked award', (string) $response->getContent());
        $this->assertSame('Untouched award', $this->other->fresh()->name);
        $this->assertSame(1, Award::query()->count(), 'No record was created either.');
    }

    #[Test]
    public function the_server_still_sets_the_record_id_on_the_first_save(): void
    {
        Livewire::actingAs($this->editor)->test(AwardForm::class)
            ->set('form.name', 'New award')
            ->set('form.year', '2001')
            ->call('autosave')
            ->assertSet('recordId', Award::query()->whereKeyNot($this->other->getKey())->value('id'))
            ->assertNotSet('recordId', null);
    }

    #[Test]
    public function saving_publishing_and_autosaving_check_the_policy_again(): void
    {
        $component = Livewire::actingAs($this->editor)->test(AwardForm::class, ['award' => $this->other])->assertOk();
        $form = $component->instance();
        $form->form['name'] = 'Changed after access ended';

        // The editor may no longer change this award (a narrower permission, say).
        Gate::before(fn (User $user, string $ability) => in_array($ability, ['update', 'create'], true) ? false : null);

        foreach ([
            'save' => fn () => $form->save(),
            'publish' => fn () => $form->publish(),
            'autosave' => fn () => $form->autosave(),
            'store' => fn () => (fn () => $this->store(['name' => 'Changed after access ended', 'status' => ContentStatus::Draft->value]))->call($form),
        ] as $method => $run) {
            try {
                $run();
                $this->fail($method.' saved without checking the policy again.');
            } catch (AuthorizationException) {
                // Refused, as it should be.
            }
        }

        $this->assertSame('Untouched award', $this->other->fresh()->name);
    }

    #[Test]
    public function an_update_request_after_access_ended_is_refused(): void
    {
        $component = Livewire::actingAs($this->editor)->test(AwardForm::class, ['award' => $this->other])->assertOk();

        Gate::before(fn (User $user, string $ability) => $ability === 'update' ? false : null);

        $component->set('form.name', 'Changed after access ended')->assertForbidden();
        $this->assertSame('Untouched award', $this->other->fresh()->name);
    }
}
