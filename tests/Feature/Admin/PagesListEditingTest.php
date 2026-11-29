<?php

namespace Tests\Feature\Admin;

use App\Constants\Disks;
use App\Constants\Locales;
use App\Constants\PageBlocks;
use App\Constants\Pages;
use App\Livewire\Admin\Pages\Edit;
use App\Models\User;
use Database\Seeders\PageContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Admin › Pages: the lists editors add to (the home page's chapters, figures and cards, footer
 * links, conduct rules) in two languages. A new item stays on screen until it is filled in, each
 * Arabic text stays with its own item, what is emptied stays emptied, and the Arabic of items an
 * editor did not translate is the built-in Arabic whatever the dashboard's language.
 */
class PagesListEditingTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Disks::PUBLIC);
        $this->seed(PageContentSeeder::class);
        $this->editor = User::factory()->editor()->create();
    }

    #[Test]
    public function a_newly_added_chapter_stays_in_the_editor_through_autosave_and_save_but_is_not_stored_blank(): void
    {
        $this->publishChapters([$this->chapter('1960–1969', 'First')]);

        $editor = $this->edit()->call('addItem', 'chapter_items');
        $this->assertCount(2, $editor->get('form.chapter_items'));

        $editor->call('autosave')->assertHasNoErrors();
        $this->assertCount(2, $editor->get('form.chapter_items'));
        $this->assertCount(2, $editor->get('arabic.chapter_items'));

        $editor->call('save')->assertHasNoErrors();
        $this->assertCount(2, $editor->get('form.chapter_items'));

        // The blank chapter is the editor's own: it is never stored, so a reload shows the one chapter.
        $this->assertCount(1, $this->edit()->get('form.chapter_items'));
        $this->assertSame(1, substr_count($this->get('/')->getContent(), '<article class="life-chapter"'));
    }

    #[Test]
    public function a_blank_chapter_added_in_the_middle_stays_at_its_place_after_a_save(): void
    {
        $this->publishChapters([$this->chapter('1960–1969', 'First'), $this->chapter('1970–1979', 'Second')]);

        $editor = $this->edit()
            ->call('addItem', 'chapter_items')
            ->call('moveItem', 'chapter_items', 2, -1)
            ->call('autosave');

        $this->assertSame(['1960–1969', null, '1970–1979'], array_map(fn (array $item) => $item['years'] ?: null, $editor->get('form.chapter_items')));
    }

    #[Test]
    public function a_chapter_written_only_in_arabic_is_kept_and_shows_on_arabic_pages_only(): void
    {
        $this->publishChapters([$this->chapter('1960–1969', 'First')]);

        $this->edit()
            ->call('addItem', 'chapter_items')
            ->set('arabic.chapter_items.1.m1_title', 'فصل عربي جديد')
            ->call('publish')
            ->assertHasNoErrors();

        $this->get('/ar')->assertSee('فصل عربي جديد');
        $this->assertSame(1, substr_count($this->get('/')->getContent(), '<article class="life-chapter"'));

        // Reopened, the Arabic is still on the second item.
        $editor = $this->edit();
        $this->assertCount(2, $editor->get('form.chapter_items'));
        $this->assertSame('فصل عربي جديد', $editor->get('arabic.chapter_items.1.m1_title'));
    }

    #[Test]
    public function arabic_stays_with_its_own_chapter_when_a_blank_chapter_sits_before_it(): void
    {
        $this->publishChapters([$this->chapter('1960–1969', 'First'), $this->chapter('1970–1979', 'Second')]);

        $this->edit()
            ->call('addItem', 'chapter_items')
            ->call('moveItem', 'chapter_items', 2, -1)
            ->set('arabic.chapter_items.2.m1_title', 'الثاني')
            ->call('publish')
            ->assertHasNoErrors();

        $this->assertStringContainsString('الثاني', $this->arabicChapter('1970–1979'));
        $this->assertStringNotContainsString('الثاني', $this->arabicChapter('1960–1969'));
    }

    #[Test]
    public function arabic_stays_with_its_own_chapter_when_an_earlier_chapter_loses_its_english(): void
    {
        $this->edit()
            ->set('form.chapter_items', [$this->chapter('1960–1969', 'First'), $this->chapter('1970–1979', 'Second')])
            ->set('arabic.chapter_items.0.m1_title', 'الأول')
            ->set('arabic.chapter_items.1.m1_title', 'الثاني')
            ->call('publish')->assertHasNoErrors();

        $this->edit()
            ->set('form.chapter_items.0', ['years' => '', 'm1_title' => '', 'm1_year' => ''])
            ->call('publish')->assertHasNoErrors();

        $second = $this->arabicChapter('1970–1979');
        $this->assertStringContainsString('الثاني', $second);
        $this->assertStringNotContainsString('الأول', $second);
        // The first chapter still has its Arabic, so it stays on the Arabic page and leaves the English one.
        $this->get('/ar')->assertSee('الأول');
        $this->get('/')->assertDontSee('First')->assertSee('Second');
    }

    #[Test]
    public function the_arabic_of_every_chapter_reads_back_and_survives_an_unrelated_save(): void
    {
        $this->edit()
            ->set('form.chapter_items', [$this->chapter('1960–1969', 'First'), $this->chapter('1970–1979', 'Second'), $this->chapter('1980–1989', 'Third')])
            ->set('arabic.chapter_items.0.m1_title', 'الأول')
            ->set('arabic.chapter_items.1.m1_title', 'الثاني')
            ->set('arabic.chapter_items.2.m1_title', 'الثالث')
            ->call('publish')->assertHasNoErrors();

        $editor = $this->edit();
        $this->assertSame(['الأول', 'الثاني', 'الثالث'], array_column($editor->get('arabic.chapter_items'), 'm1_title'));

        $editor->set('form.hero_label', 'Unrelated edit')->call('publish')->assertHasNoErrors();

        $this->get('/ar')->assertSeeInOrder(['الأول', 'الثاني', 'الثالث']);
    }

    #[Test]
    public function removing_every_chapter_stays_removed_after_autosave_and_once_published(): void
    {
        $this->publishChapters([$this->chapter('1960–1969', 'First')]);

        $editor = $this->edit()->call('removeItem', 'chapter_items', 0)->call('autosave');
        $this->assertCount(0, $editor->get('form.chapter_items'));
        $this->get('/')->assertSee('First'); // still a draft

        $this->assertCount(0, $this->edit()->get('form.chapter_items'));

        $editor->call('publish')->assertHasNoErrors();
        $this->get('/')->assertDontSee('First');
    }

    #[Test]
    public function cleared_arabic_stays_cleared_after_autosave(): void
    {
        $this->edit()
            ->set('arabic.hero_label', 'في ذكرى')
            ->set('form.chapter_items', [$this->chapter('1960–1969', 'First')])
            ->set('arabic.chapter_items.0.m1_title', 'الأول')
            ->call('publish')->assertHasNoErrors();

        $editor = $this->edit()
            ->set('arabic.hero_label', '')
            ->set('arabic.chapter_items.0.m1_title', '')
            ->call('autosave');

        $this->assertSame('', $editor->get('arabic.hero_label'));
        $this->assertSame('', $editor->get('arabic.chapter_items.0.m1_title'));
        $this->assertSame('', $this->edit()->get('arabic.hero_label'));

        // Discarding the draft brings the published Arabic back.
        $editor->call('discardDraft');
        $this->assertSame('في ذكرى', $editor->get('arabic.hero_label'));
        $this->assertSame('الأول', $editor->get('arabic.chapter_items.0.m1_title'));
    }

    #[Test]
    public function translating_one_built_in_item_from_an_english_dashboard_keeps_the_built_in_arabic_of_the_others(): void
    {
        $work = __('Work', [], Locales::AR);
        $rules = array_column(PageBlocks::get(Pages::COMMUNITY, 'conduct')->default, 'text');
        $secondRule = __($rules[1], [], Locales::AR);
        $this->assertNotSame('Work', $work);
        $this->assertNotSame($rules[1], $secondRule);

        app()->setLocale(Locales::EN);
        Livewire::actingAs($this->editor)->test(Edit::class, ['page' => Pages::NAVIGATION])
            ->assertSee('placeholder="'.e($work).'"', false)
            ->set('arabic.chapters.0.label', 'الحياة')
            ->call('publish')->assertHasNoErrors();

        app()->setLocale(Locales::EN);
        Livewire::actingAs($this->editor)->test(Edit::class, ['page' => Pages::COMMUNITY])
            ->set('arabic.conduct.0.text', 'قاعدة مترجمة')
            ->call('publish')->assertHasNoErrors();

        preg_match('/<nav class="site-chapters[^>]*>(.*?)<\/nav>/s', $this->get('/ar/about')->getContent(), $nav);
        $this->assertStringContainsString('الحياة', $nav[1]);
        $this->assertStringContainsString($work, $nav[1]);

        $this->get('/ar/community')->assertSee('قاعدة مترجمة')->assertSee($secondRule);
        $this->get('/community')->assertSee($rules[0])->assertDontSee('قاعدة مترجمة');
    }

    #[Test]
    public function english_and_arabic_words_show_on_their_own_pages_and_shared_fields_on_both(): void
    {
        $this->edit()
            ->set('form.chapter_items', [['years' => '1960–1969', 'm1_title' => 'Old title', 'm1_label' => 'Award']])
            ->set('arabic.chapter_items.0.m1_label', 'جائزة')
            ->call('publish')->assertHasNoErrors();

        $this->edit()
            ->set('form.chapter_items.0.m1_title', 'New title')
            ->set('form.chapter_items.0.years', '1965–1975')
            ->call('publish')->assertHasNoErrors();

        $this->get('/')->assertSee('New title')->assertSee('1965–1975')->assertDontSee('جائزة');
        // The untranslated title follows the English; the translated kind and the shared years show too.
        $this->get('/ar')->assertSee('New title')->assertDontSee('Old title')->assertSee('جائزة')->assertSee('1965–1975');
    }

    #[Test]
    public function a_milestone_opened_with_add_milestone_follows_its_chapter_when_items_move_or_go(): void
    {
        $this->publishChapters([$this->chapter('1960–1969', 'First'), $this->chapter('1970–1979', 'Second'), $this->chapter('1980–1989', 'Third')]);

        $editor = $this->edit()
            ->call('addGroup', 'chapter_items', 2, 'Milestone 2')
            ->call('moveItem', 'chapter_items', 2, -1);
        $this->assertSame(['Milestone 2'], $editor->get('addedGroups.chapter_items.1'));
        $this->assertSame([], $editor->get('addedGroups.chapter_items.2'));

        $editor->call('removeItem', 'chapter_items', 0);
        $this->assertSame(['Milestone 2'], $editor->get('addedGroups.chapter_items.0'));
        $this->assertEmpty($editor->get('addedGroups.chapter_items.1'));
    }

    /**
     * @return array<string, string>
     */
    private function chapter(string $years, string $title): array
    {
        return ['years' => $years, 'm1_title' => $title, 'm1_year' => substr($years, 0, 4)];
    }

    /**
     * The Home editor, opened from an English dashboard (public requests in a test leave their own locale behind).
     */
    private function edit(): Testable
    {
        app()->setLocale(Locales::EN);

        return Livewire::actingAs($this->editor)->test(Edit::class, ['page' => Pages::HOME]);
    }

    /**
     * @param  list<array<string, string>>  $chapters
     */
    private function publishChapters(array $chapters): void
    {
        $this->edit()->set('form.chapter_items', $chapters)->call('publish')->assertHasNoErrors();
    }

    /**
     * The markup of the chapter with these years on the Arabic home page.
     */
    private function arabicChapter(string $years): string
    {
        $chapters = explode('<article class="life-chapter"', $this->get('/ar')->getContent());

        foreach (array_slice($chapters, 1) as $chapter) {
            if (str_contains($chapter, $years)) {
                return $chapter;
            }
        }

        $this->fail('No chapter for '.$years.' on the Arabic home page.');
    }
}
