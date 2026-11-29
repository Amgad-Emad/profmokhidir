<?php

namespace Tests\Feature\Pages;

use App\Constants\Disks;
use App\Constants\Locales;
use App\Constants\MediaProperties;
use App\Constants\PageDefinitions\HomeBlocks;
use App\Constants\Pages;
use App\Livewire\Admin\Pages\Edit;
use App\Models\Award;
use App\Models\PageBlock;
use App\Models\User;
use App\Services\AwardService;
use App\Services\HomeSectionsImportService;
use App\Services\PageService;
use App\Support\PlaceholderImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Each milestone of "A life in chapters" shows its own photo (the award's medal,
 * shield or certificate) beside its words, in both languages. The import gives
 * each award's milestone the award's first photo, also on a home page filled
 * before milestones had photos; editors change or remove it in Pages › Home.
 */
class HomeMilestonePhotosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Disks::PUBLIC);
        Queue::fake();
    }

    #[Test]
    public function each_award_milestone_shows_the_awards_own_photo_beside_its_words_in_both_languages(): void
    {
        $this->award('University Medal', 1986, 'A silver medal on blue velvet.', 'ميدالية فضية على مخمل أزرق.');
        $this->award('Fellowship', 1988);

        app(PageService::class)->install();
        app(HomeSectionsImportService::class)->import();

        $chapter = $this->chapterMarkup($this->get('/')->assertOk()->getContent());
        $this->assertSame(1, substr_count($chapter, 'milestone--with-photo'));
        $this->assertMatchesRegularExpression('/<li class="milestone milestone--with-photo">\s*<div class="milestone__photo">.*?alt="A silver medal on blue velvet\.".*?<\/div>\s*<div class="milestone__text">.*?University Medal/s', $chapter);
        $this->assertStringContainsString('<li class="milestone">', $chapter, 'A milestone without a photo keeps its words alone');

        $arabic = $this->chapterMarkup($this->get('/ar')->assertOk()->getContent());
        $this->assertStringContainsString('alt="ميدالية فضية على مخمل أزرق."', $arabic);

        app()->setLocale(Locales::EN);
    }

    #[Test]
    public function chapters_saved_before_milestones_had_photos_gain_them_once_and_an_editors_choice_is_kept(): void
    {
        $medal = $this->award('University Medal', 1986, 'A silver medal.', 'ميدالية فضية.');
        $this->award('Shield', 1987, 'A shield.', 'درع.');
        $photo = (int) app(AwardService::class)->images($medal)->first()->getKey();

        $pages = app(PageService::class);
        $pages->install();
        $home = $pages->findByKey(Pages::HOME);

        // Saved before milestones had photos (no m1_media_id at all); the second chapter's photo was since removed by an editor.
        $english = [
            ['years' => '1980–1989', 'm1_year' => '1986', 'm1_title' => 'University Medal'],
            ['years' => '1980–1989', 'm1_year' => '1987', 'm1_title' => 'Shield', 'm1_media_id' => null],
        ];
        $arabic = [
            ['years' => '1980–1989', 'm1_year' => '1986', 'm1_title' => 'ميدالية الجامعة'],
            ['years' => '1980–1989', 'm1_year' => '1987', 'm1_title' => 'درع', 'm1_media_id' => null],
        ];
        PageBlock::query()->where('page_id', $home->getKey())->where('key', HomeBlocks::CHAPTER_ITEMS)->update([
            'value' => json_encode(['en' => $english, 'ar' => $arabic], JSON_UNESCAPED_UNICODE),
            'draft_value' => json_encode(['en' => $english], JSON_UNESCAPED_UNICODE),
        ]);

        $import = app(HomeSectionsImportService::class);
        $import->import();

        $block = PageBlock::query()->where('page_id', $home->getKey())->where('key', HomeBlocks::CHAPTER_ITEMS)->firstOrFail();
        $this->assertSame($photo, $block->getTranslation('value', 'en', false)[0]['m1_media_id']);
        $this->assertSame($photo, $block->getTranslation('value', 'ar', false)[0]['m1_media_id'], 'The Arabic chapter shows the same photo');
        $this->assertSame($photo, $block->getTranslation('draft_value', 'en', false)[0]['m1_media_id'], 'A pending draft gains it too');
        $this->assertNull($block->getTranslation('value', 'en', false)[1]['m1_media_id'], 'A photo an editor removed stays removed');
        $this->assertSame('ميدالية الجامعة', $block->getTranslation('value', 'ar', false)[0]['m1_title']);

        $this->assertFalse($import->fillMilestonePhotos($home->refresh()), 'A second run changes nothing');
    }

    #[Test]
    public function an_editor_gives_a_milestone_its_own_photo_and_takes_it_away_without_touching_the_chapter_photo(): void
    {
        app(PageService::class)->install();
        $editor = User::factory()->editor()->create();
        app()->setLocale(Locales::EN);

        $component = Livewire::actingAs($editor)->test(Edit::class, ['page' => Pages::HOME])
            ->set('form.chapter_items', [['years' => '1980–1989', 'm1_year' => '1986', 'm1_title' => 'University Medal']])
            ->set('uploads.chapter_items.0.media_id', UploadedFile::fake()->image('chapter.jpg', 800, 600))
            ->set('uploads.chapter_items.0.m1_media_id', UploadedFile::fake()->image('medal.jpg', 600, 600))
            ->assertHasNoErrors();

        $chapterPhoto = $component->get('form.chapter_items.0.media_id');
        $medalPhoto = $component->get('form.chapter_items.0.m1_media_id');
        $this->assertNotNull($chapterPhoto);
        $this->assertNotNull($medalPhoto);
        $this->assertNotSame($chapterPhoto, $medalPhoto);
        $component->assertSee("removeListImage('chapter_items', 0, 'm1_media_id')");

        $component->call('publish')->assertHasNoErrors();
        $this->assertStringContainsString('milestone--with-photo', $this->chapterMarkup($this->get('/')->getContent()));

        app()->setLocale(Locales::EN);
        $component->call('removeListImage', HomeBlocks::CHAPTER_ITEMS, 0, 'm1_media_id')
            ->assertSet('form.chapter_items.0.m1_media_id', null)
            ->assertSet('form.chapter_items.0.media_id', $chapterPhoto)
            ->call('publish')
            ->assertHasNoErrors();

        $chapter = $this->chapterMarkup($this->get('/')->getContent());
        $this->assertStringNotContainsString('milestone--with-photo', $chapter);
        $this->assertStringContainsString('life-chapter__photo', $chapter, 'The chapter keeps its own photo');

        app()->setLocale(Locales::EN);
    }

    #[Test]
    public function every_photo_in_the_chapters_opens_full_size_in_the_lightbox(): void
    {
        $this->award('University Medal', 1986, 'A silver medal on blue velvet.', 'ميدالية فضية على مخمل أزرق.');

        app(PageService::class)->install();
        app(HomeSectionsImportService::class)->import();

        $html = $this->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<section class="life[^"]*"[^>]*x-data="lightbox"/', $html);
        $this->assertStringContainsString('<dialog', explode('<section class="life', $html)[1]);
        $this->assertMatchesRegularExpression('/<div class="milestone__photo">\s*<figure[^>]*>\s*<a\s[^>]*class="photo__link[^"]*"[^>]*data-lightbox-item[^>]*data-lightbox-alt="A silver medal on blue velvet\."/s', $html);
        $this->assertStringContainsString('View larger', $this->chapterMarkup($html));

        $arabic = $this->get('/ar')->assertOk()->getContent();
        $this->assertStringContainsString('data-lightbox-alt="ميدالية فضية على مخمل أزرق."', $arabic);

        app()->setLocale(Locales::EN);
    }

    private function award(string $name, int $year, ?string $alt = null, ?string $arabicAlt = null): Award
    {
        $award = Award::factory()->published()->create(['name' => $name, 'organisation' => null, 'year' => $year, 'description' => null]);

        if ($alt !== null) {
            app(AwardService::class)->addImage($award, PlaceholderImage::grey(64, 64), [
                MediaProperties::ALT_TEXT => $alt,
                MediaProperties::TRANSLATIONS => [Locales::AR => [MediaProperties::ALT_TEXT => $arabicAlt]],
            ]);
        }

        return $award;
    }

    /**
     * The markup of the first chapter of "A life in chapters".
     */
    private function chapterMarkup(string $html): string
    {
        $parts = explode('<article class="life-chapter"', $html);
        $this->assertGreaterThan(1, count($parts), 'The home page shows its chapters');

        return explode('</article>', $parts[1])[0];
    }
}
