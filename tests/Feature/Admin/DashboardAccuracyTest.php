<?php

namespace Tests\Feature\Admin;

use App\Constants\AdminUx;
use App\Constants\Disks;
use App\Constants\Pages;
use App\Constants\Placeholders;
use App\Livewire\Admin\Pages\Edit;
use App\Livewire\Admin\Publications\Index as PublicationIndex;
use App\Models\Award;
use App\Models\Commentary;
use App\Models\Publication;
use App\Models\User;
use App\Services\LaunchReadinessService;
use App\Services\TermTranslationService;
use App\Constants\TermVocabulary;
use Database\Seeders\PageContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The dashboard tells the truth: the launch checklist counts the Arabic
 * sample-text marker and the pages still waiting for Arabic, and its links
 * open the lists already filtered; "select all" works on any page of a list;
 * a ticked row that leaves the view is no longer selected; the preview keeps
 * working past its first link; drafts' tags can be named in Arabic.
 */
class DashboardAccuracyTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Disks::PUBLIC);
        $this->seed(PageContentSeeder::class);
        $this->editor = User::factory()->editor()->create();
        $this->actingAs($this->editor);
    }

    #[Test]
    public function the_launch_checklist_counts_arabic_sample_text_and_links_to_the_filtered_list(): void
    {
        Award::factory()->published()->create(['name' => ['en' => 'Order of Merit', 'ar' => Placeholders::MARKER_AR.' وسام']]);

        $checks = collect(app(LaunchReadinessService::class)->placeholders());
        $award = $checks->firstWhere('key', 'placeholders-award');

        $this->assertNotNull($award, 'The Arabic marker counts as sample text');
        $this->assertStringContainsString('filters%5Bplaceholder%5D=1', (string) $award['url']);
    }

    #[Test]
    public function the_launch_checklist_counts_pages_waiting_for_arabic(): void
    {
        $this->assertTrue(app(LaunchReadinessService::class)->translations()['done']);

        Livewire::test(Edit::class, ['page' => Pages::AWARDS])->set('form.empty', 'Honours will be listed soon.')->call('publish');

        $check = app(LaunchReadinessService::class)->translations();
        $this->assertFalse($check['done']);
        $this->assertStringContainsString('filters%5Bneeds_arabic%5D=1', (string) $check['url']);
        $this->assertSame(__('Translate :section', ['section' => __('Pages')]), $check['action']);
    }

    #[Test]
    public function select_all_matching_works_on_any_page_and_a_row_that_leaves_the_view_is_unticked(): void
    {
        Publication::factory()->draft()->count(30)->create();

        $list = Livewire::withQueryParams(['page' => 2])->test(PublicationIndex::class)->call('selectAllMatching');
        $this->assertCount(30, $list->get('selected'));

        // In the Drafts view, a ticked draft that is published leaves the view and the selection.
        $draft = Publication::query()->orderBy('id')->first();
        $list = Livewire::test(PublicationIndex::class)
            ->set('filters', ['status' => 'draft'])
            ->set('selected', [$draft->getKey(), Publication::query()->orderBy('id')->skip(1)->first()->getKey()])
            ->call('togglePublished', $draft->getKey());

        $this->assertNotContains($draft->getKey(), $list->get('selected'));
        $this->assertCount(1, $list->get('selected'));
    }

    #[Test]
    public function every_save_hands_the_preview_fresh_signed_addresses(): void
    {
        Livewire::test(Edit::class, ['page' => Pages::HOME])
            ->set('form.hero_label', 'In memory of')
            ->call('save')
            ->assertDispatched(AdminUx::EVENT_SAVED, fn (string $event, array $params): bool => str_contains((string) ($params['urls']['page'] ?? ''), 'signature='));
    }

    #[Test]
    public function a_tag_used_only_on_a_draft_commentary_can_be_named_in_arabic(): void
    {
        Commentary::factory()->draft()->create(['tags' => ['Soil science']]);

        $this->assertContains('Soil science', app(TermTranslationService::class)->termsInUse(TermVocabulary::CommentaryTag));
    }
}
