<?php

namespace Tests\Feature\Pages;

use App\Constants\Disks;
use App\Constants\Locales;
use App\Constants\MediaProperties;
use App\Constants\PageDefinitions\HomeBlocks;
use App\Constants\Pages;
use App\Models\Album;
use App\Models\Award;
use App\Models\Video;
use App\Services\AlbumService;
use App\Services\AwardService;
use App\Services\MediaService;
use App\Services\PageService;
use App\Support\PlaceholderImage;
use Database\Seeders\StakeholderArchiveSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * No page shows the same picture or the same description twice: the home page
 * shows each picture once (an album photo and its award copy are one picture),
 * each video's event line shows once per page, a label never repeats the
 * heading under it, and the archive lists the honorary doctorate once.
 */
class NothingShownTwiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Disks::PUBLIC);
        Queue::fake();
    }

    #[Test]
    public function the_home_page_shows_each_picture_once_beside_its_milestone(): void
    {
        $album = Album::factory()->published()->create();
        $award = Award::factory()->published()->create(['name' => 'University Medal', 'year' => 1986]);
        // The same archive photo twice: the album's copy and the award's copy.
        $same = [MediaProperties::ARCHIVE_FILE_HASH => 'same-file', MediaProperties::ALT_TEXT => 'A silver medal.'];
        $albumCopy = app(AlbumService::class)->addPhoto($album, PlaceholderImage::grey(64, 64), $same + [MediaProperties::YEAR => 1986]);
        $awardCopy = app(AwardService::class)->addImage($award, PlaceholderImage::grey(64, 64), $same);
        $other = app(AlbumService::class)->addPhoto($album, PlaceholderImage::grey(80, 60), [MediaProperties::ALT_TEXT => 'A ceremony.']);

        $this->assertSame(MediaService::pictureKey($albumCopy), MediaService::pictureKey($awardCopy));
        $this->assertNotSame(MediaService::pictureKey($albumCopy), MediaService::pictureKey($other));

        $pages = app(PageService::class);
        $pages->install();
        $pages->publishBlocks($pages->findByKey(Pages::HOME), [
            HomeBlocks::CHAPTER_ITEMS => [
                ['years' => '1980–1989', 'm1_year' => '1986', 'm1_title' => 'University Medal', 'm1_media_id' => $awardCopy->getKey(), 'media_id' => $albumCopy->getKey(), 'alt_text' => 'A silver medal.'],
                ['years' => '1990–1999', 'm1_year' => '1995', 'm1_title' => 'Fellowship', 'media_id' => $other->getKey(), 'alt_text' => 'A ceremony.'],
            ],
            HomeBlocks::STORY_CARDS => [['title' => 'His life', 'line' => 'Read on.', 'route' => 'about', 'media_id' => $albumCopy->getKey()]],
        ]);

        $html = $this->get('/')->assertOk()->getContent();
        $chapters = explode('<article class="life-chapter"', $html);

        // The page itself (the header's menu card is the site's, on every page).
        $main = explode('</main>', explode('<main', $html, 2)[1])[0];
        $this->assertSame(1, preg_match_all('/\salt="A silver medal\."/', $main), 'The medal shows once, beside its milestone');
        $this->assertStringContainsString('milestone--with-photo', $chapters[1]);
        $this->assertStringNotContainsString('life-chapter__photo', $chapters[1], 'Its chapter does not show it again');
        $this->assertStringContainsString('life-chapter__photo', $chapters[2], 'A different picture still shows');
        $this->assertSame(1, preg_match_all('/\salt="A ceremony\."/', $main));
    }

    #[Test]
    public function each_video_event_line_shows_once_on_a_page(): void
    {
        $event = ['event' => 'Graduation ceremony', 'location' => 'Omdurman', 'date' => '2019-10-19'];
        $first = Video::factory()->published()->featured()->create(['title' => 'Ceremony: part one', 'sort_order' => 1] + $event);
        $second = Video::factory()->published()->create(['title' => 'Ceremony: part two', 'sort_order' => 2] + $event);
        Video::factory()->published()->create(['title' => 'Opening', 'event' => 'Encyclopedia opening', 'location' => 'Khartoum', 'date' => '2013-04-17', 'sort_order' => 3]);

        $index = $this->get(route('videos'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($index, 'Graduation ceremony'), 'The two parts share one line');
        $this->assertSame(1, substr_count($index, 'Encyclopedia opening'));

        $show = $this->get(route('videos.show', $first->slug))->assertOk()->getContent();
        $this->assertStringContainsString($second->title, $show);
        $this->assertSame(1, substr_count($show, 'Graduation ceremony'), 'The other part does not repeat the event line');
    }

    #[Test]
    public function a_label_that_would_repeat_its_heading_is_left_out(): void
    {
        $arabic = $this->get('/ar/community')->assertOk()->getContent();
        app()->setLocale(Locales::EN);

        $this->assertDoesNotMatchRegularExpression('/<p class="t-label text-accent-text">\s*قدّم طلب الانضمام\s*<\/p>/u', $arabic);
        $this->assertStringContainsString('id="apply-heading"', $arabic);
    }

    #[Test]
    public function the_archive_lists_each_honour_once(): void
    {
        $manifest = StakeholderArchiveSeeder::manifest();
        // Every award also becomes a CV achievement on import, so no CV entry may name an award again.
        $honours = collect($manifest['awards'])->map(fn (array $award): string => $award['name']['ar']);
        $repeats = collect($manifest['cv'])->map(fn (array $entry): string => $entry[1]['ar'])->intersect($honours)->values()->all();

        $this->assertSame([], $repeats);
    }
}
