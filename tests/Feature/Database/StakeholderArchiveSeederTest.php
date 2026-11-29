<?php

namespace Tests\Feature\Database;

use App\Constants\Locales;
use App\Constants\MediaCollections;
use App\Constants\MediaProperties;
use App\Constants\VideoProvider;
use App\Models\Album;
use App\Models\Award;
use App\Models\CvEntry;
use App\Models\OtherItem;
use App\Models\Profile;
use App\Models\Publication;
use App\Models\TeachingMaterial;
use App\Models\Video;
use Database\Seeders\ProfileSeeder;
use Database\Seeders\StakeholderArchiveSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The stakeholders' archive lands in its sections, in both languages, and
 * retires the placeholders it replaces. Image conversions are left queued.
 */
class StakeholderArchiveSeederTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_archive_is_imported_into_every_section_and_replaces_the_placeholders(): void
    {
        Storage::fake('public');
        Storage::fake('private');
        Queue::fake();

        $this->seed(ProfileSeeder::class);
        $placeholder = Award::factory()->published()->create(['name' => '[Placeholder] Old award']);
        $real = Award::factory()->published()->create(['name' => 'An award an editor added', 'description' => null]);

        $this->seed(StakeholderArchiveSeeder::class);

        $manifest = StakeholderArchiveSeeder::manifest();

        $this->assertSoftDeleted($placeholder);
        $this->assertNotSoftDeleted($real);
        $this->assertSame(count($manifest['awards']) + 1, Award::query()->count());
        $this->assertSame(count($manifest['albums']), Album::query()->published()->count());
        $this->assertSame(count($manifest['cv']) + count($manifest['awards']), CvEntry::query()->published()->count(), 'Every certificate-backed entry, and each honour as an achievement');
        $this->assertSame(count($manifest['publications']), Publication::query()->published()->count());
        $this->assertSame(count($manifest['teaching']['materials']), TeachingMaterial::query()->published()->count());
        $this->assertSame(count($manifest['videos']), Video::query()->published()->count());

        $album = Album::query()->orderBy('sort_order')->firstOrFail();
        $this->assertSame('الدكتوراه الفخرية من جامعة الأحفاد للبنات', $album->getTranslation('title', Locales::AR));
        $this->assertCount(count($manifest['albums'][0]['photos']), $album->photos());
        $this->assertSame('ahfad-2019-portrait.jpg', $album->cover()?->file_name);
        // The portrait shows no place, so none is given; the letter that names Omdurman carries it.
        $this->assertNull($album->cover()->getCustomProperty(MediaProperties::PLACE));
        $letter = $album->photos()->first(fn ($photo): bool => $photo->file_name === 'ahfad-2019-letter.jpg');
        $this->assertSame('Omdurman', $letter?->getCustomProperty(MediaProperties::PLACE));
        $this->assertSame('أم درمان', $letter?->getCustomProperty(MediaProperties::translationPath(Locales::AR, MediaProperties::PLACE)));

        $portrait = Profile::query()->firstOrFail()->getFirstMedia(MediaCollections::PORTRAIT);
        $this->assertSame('ahfad-2019-portrait.jpg', $portrait?->file_name);

        // Every paper in the archive has its file; the works only cited in his reference lists have none.
        $withFiles = collect($manifest['publications'])->filter(fn (array $paper): bool => isset($paper['file']))->pluck('title.en')->all();
        Publication::query()->get()->each(fn (Publication $paper) => in_array($paper->getTranslation('title', 'en'), $withFiles, true)
            ? $this->assertNotNull($paper->getFirstMedia(MediaCollections::FILE), $paper->title)
            : $this->assertNull($paper->getFirstMedia(MediaCollections::FILE), $paper->title));
        $this->assertCount(4, $withFiles);
        TeachingMaterial::query()->get()->each(fn (TeachingMaterial $material) => $this->assertNotNull($material->getFirstMedia(MediaCollections::FILE), $material->title));

        $ceremony = Video::query()->where('provider', VideoProvider::File->value)->orderBy('sort_order')->firstOrFail();
        $this->assertTrue($ceremony->is_featured);
        $this->assertNotNull($ceremony->videoFile());
        $this->assertNotNull($ceremony->thumbnail());

        // Other Information: the notices on his passing, each image described in both languages.
        $memoriam = OtherItem::query()->published()->get()->first(fn (OtherItem $item): bool => $item->getTranslation('title', 'en') === 'In memoriam');
        $this->assertSame('في ذكراه', $memoriam?->getTranslation('title', Locales::AR));
        $notices = $memoriam->getMedia(MediaCollections::MEDIA);
        $this->assertSame(array_map(fn (array $image): string => basename($image['file']), $manifest['other_items'][0]['images']), $notices->pluck('file_name')->all());
        $notices->each(fn ($notice) => $this->assertNotEmpty($notice->getCustomProperty(MediaProperties::translationPath(Locales::AR, MediaProperties::ALT_TEXT)), $notice->file_name));

        $this->assertFileExists(StakeholderArchiveSeeder::ARCHIVE_PATH.'/photos/ahfad-2019-portrait.jpg', 'The archive files are copied, never moved.');
    }

    #[Test]
    public function running_the_import_twice_adds_nothing_the_second_time(): void
    {
        Storage::fake('public');
        Storage::fake('private');
        Queue::fake();

        $this->seed(StakeholderArchiveSeeder::class);
        $this->assertSame('الأستاذ الدكتور محمد عثمان خضر', Profile::query()->firstOrFail()->getTranslation('name', Locales::AR), 'A new site gets its profile from the archive.');
        $awards = Award::query()->count();
        $albums = Album::query()->count();

        $this->seed(StakeholderArchiveSeeder::class);

        $this->assertSame($awards, Award::query()->count());
        $this->assertSame($albums, Album::query()->count());
        $this->assertSame(1, OtherItem::query()->count(), 'The In memoriam item is added once.');
    }

    #[Test]
    public function running_it_again_adds_the_videos_an_earlier_import_did_not_create(): void
    {
        Storage::fake('public');
        Storage::fake('private');
        Queue::fake();

        $this->seed(StakeholderArchiveSeeder::class);
        $expected = Video::query()->count();
        $this->assertGreaterThan(0, $expected);

        // An import that stopped before the videos, or one made before they were in the archive.
        Video::query()->get()->each(fn (Video $video) => $video->forceDelete());

        $this->seed(StakeholderArchiveSeeder::class);

        $this->assertSame($expected, Video::query()->published()->count());
        $this->assertTrue(Video::query()->get()->every(fn (Video $video): bool => $video->thumbnail() !== null));

        // A recording an editor has since moved to the trash is not brought back.
        $trashed = Video::query()->firstOrFail();
        $trashed->delete();
        $this->seed(StakeholderArchiveSeeder::class);

        $this->assertSame($expected, Video::withTrashed()->count());
        $this->assertSoftDeleted($trashed);
    }

    #[Test]
    public function running_it_again_on_an_earlier_import_offers_the_award_photos_to_the_home_timeline(): void
    {
        Storage::fake('public');
        Storage::fake('private');
        Queue::fake();

        $this->seed(StakeholderArchiveSeeder::class);

        // An import made before the timeline flags existed.
        foreach (\App\Models\Media::query()->where('collection_name', MediaCollections::PHOTOS)->get() as $photo) {
            $photo->forgetCustomProperty(MediaProperties::ON_TIMELINE);
            $photo->save();
        }
        app(\App\Services\AlbumService::class)->flushCache();
        $chapters = collect(app(\App\Services\HomeTimelineService::class)->chapters())->keyBy('decade');
        $this->assertSame('ahfad-2019-certificate.jpg', $chapters[2010]['photo']?->file_name, 'Before: the 2010s show a scanned certificate.');

        $this->seed(StakeholderArchiveSeeder::class);

        $chapters = collect(app(\App\Services\HomeTimelineService::class)->chapters())->keyBy('decade');
        $this->assertSame([1980, 1990, 2000, 2010], $chapters->keys()->all(), 'Only decades with a dated honour.');
        $this->assertSame('honour-1986-yarmouk-shield.jpg', $chapters[1980]['photo']?->file_name);
        $this->assertSame('ahfad-2019-conferral.jpg', $chapters[2010]['photo']?->file_name, 'After: the photograph of the honour itself.');
    }

    #[Test]
    public function every_award_gets_its_photographs_and_an_earlier_import_is_given_them_once(): void
    {
        Storage::fake('public');
        Storage::fake('private');
        Queue::fake();

        $this->seed(StakeholderArchiveSeeder::class);

        $awards = app(\App\Services\AwardService::class);
        $byName = Award::query()->get()->keyBy(fn (Award $award): string => $award->getTranslation('name', Locales::DEFAULT));

        foreach (StakeholderArchiveSeeder::manifest()['awards'] as $entry) {
            $images = $awards->images($byName[$entry['name']['en']]);
            $this->assertSame($entry['images'], $images->pluck('file_name')->all(), $entry['name']['en']);
            $this->assertNotNull($images->first()->getCustomProperty(MediaProperties::ALT_TEXT), 'Award images carry the album description');
            $this->assertNull($images->first()->getCustomProperty(MediaProperties::ON_TIMELINE), 'The timeline keeps reading the album copies');
        }

        $medal = $byName['University Medal'];
        $this->assertSame(['honour-squ-medal.jpg', 'honour-squ-case.jpg'], $awards->images($medal)->pluck('file_name')->all());

        // An import made before awards had photographs; an editor's own choice is kept.
        foreach ($awards->images($medal) as $image) {
            $awards->removeImage($image);
        }
        $this->seed(StakeholderArchiveSeeder::class);
        $this->seed(StakeholderArchiveSeeder::class);

        $this->assertSame(['honour-squ-medal.jpg', 'honour-squ-case.jpg'], $awards->images($medal->fresh())->pluck('file_name')->all());
        $this->assertSame(
            collect(StakeholderArchiveSeeder::manifest()['awards'])->sum(fn (array $entry): int => count($entry['images'])),
            \App\Models\Media::query()->where('collection_name', MediaCollections::AWARD_IMAGES)->count(),
        );
    }

    #[Test]
    public function an_earlier_import_gains_the_cv_entries_and_cited_works_it_lacked_once(): void
    {
        Storage::fake('public');
        Storage::fake('private');
        Queue::fake();

        $this->seed(StakeholderArchiveSeeder::class);
        $manifest = StakeholderArchiveSeeder::manifest();

        $doha = CvEntry::query()->get()->first(fn (CvEntry $entry): bool => $entry->getTranslation('title', 'en') === 'Meeting of the Federation of Arab Scientific Research Councils');
        $this->assertSame('Federation of Arab Scientific Research Councils, Doha, Qatar', $doha?->getTranslation('organisation', 'en'));
        $honour = CvEntry::query()->get()->first(fn (CvEntry $entry): bool => $entry->getTranslation('title', 'en') === 'Gold Order of Science, Letters and Arts');
        $this->assertSame([\App\Constants\CvSection::Achievement, 2002, 2002], [$honour?->section, $honour?->start_year, $honour?->end_year]);

        $book = Publication::query()->get()->first(fn (Publication $work): bool => $work->getTranslation('title', 'en') === 'Principles and Methods of Plant Breeding');
        $this->assertSame([2002, 'Mahira Printing and Publishing, Khartoum North'], [$book?->year, $book?->venue_publisher]);
        $this->assertSame('Ali Elkhidir Kambal and Mohamed Osman Khidir', Publication::query()->get()->first(fn (Publication $work): bool => $work->getTranslation('title', 'en') === 'Genetically Modified Crops')?->authors);

        // An import made before these were in the archive; an editor's deletion is respected.
        $doha->forceDelete();
        $book->delete();
        $this->seed(StakeholderArchiveSeeder::class);
        $this->seed(StakeholderArchiveSeeder::class);

        $this->assertSame(count($manifest['cv']) + count($manifest['awards']), CvEntry::query()->count());
        $this->assertSame(count($manifest['publications']) - 1, Publication::query()->count(), 'The trashed book is not brought back');
    }

    #[Test]
    public function a_run_after_an_interrupted_one_adds_only_what_is_missing_and_respects_deletions(): void
    {
        Storage::fake('public');
        Storage::fake('private');
        Queue::fake();
        $manifest = StakeholderArchiveSeeder::manifest();

        $this->seed(StakeholderArchiveSeeder::class);
        $photos = \App\Models\Media::query()->count();

        // As if a run had stopped after the first album: the others, and an award, were never created.
        $albums = Album::query()->orderBy('id')->get();
        $albums->slice(1)->each(fn (Album $album) => $album->forceDelete());
        Award::query()->orderBy('id')->firstOrFail()->forceDelete();
        // And an editor deleted one album on purpose.
        $deleted = Album::query()->firstOrFail();
        app(\App\Services\AlbumService::class)->delete($deleted);

        $this->seed(StakeholderArchiveSeeder::class);

        $this->assertSame(count($manifest['albums']) - 1, Album::query()->count(), 'Missing albums are added back; the deleted one is not');
        $this->assertSoftDeleted($deleted);
        $this->assertSame(count($manifest['awards']), Award::query()->count());

        // A third run changes nothing.
        $counts = [Album::query()->count(), Award::query()->count(), CvEntry::query()->count(), \App\Models\Media::query()->count()];
        $this->seed(StakeholderArchiveSeeder::class);
        $this->assertSame($counts, [Album::query()->count(), Award::query()->count(), CvEntry::query()->count(), \App\Models\Media::query()->count()]);
        $this->assertGreaterThan(0, $photos);
    }

    #[Test]
    public function every_imported_image_is_recognised_as_untouched_so_later_archive_corrections_reach_it(): void
    {
        Storage::fake('public');
        Storage::fake('private');
        Queue::fake();

        $this->seed(StakeholderArchiveSeeder::class);

        $details = new \ReflectionMethod(StakeholderArchiveSeeder::class, 'details');
        $fingerprint = new \ReflectionMethod(StakeholderArchiveSeeder::class, 'fingerprint');
        $imported = \App\Models\Media::query()->get()->filter(fn ($media): bool => $media->hasCustomProperty(MediaProperties::ARCHIVE_DETAILS_HASH));

        $this->assertGreaterThan(30, $imported->count());

        // Details the site fills in itself on saving (such as the archive treatment) are not an editor's change.
        foreach ($imported as $media) {
            $this->assertSame(
                $fingerprint->invoke(null, $details->invoke(null, $media->custom_properties)),
                $media->getCustomProperty(MediaProperties::ARCHIVE_DETAILS_HASH),
                $media->collection_name.' '.$media->file_name,
            );
        }
    }

    #[Test]
    public function a_refined_file_and_corrected_wording_replace_what_was_imported_but_an_editors_wording_is_kept(): void
    {
        Storage::fake('public');
        Storage::fake('private');
        Queue::fake();

        $this->seed(StakeholderArchiveSeeder::class);
        $album = Album::query()->orderBy('sort_order')->firstOrFail();
        [$first, $second] = $album->photos()->values()->all();
        $archiveCaption = $first->getCustomProperty(MediaProperties::CAPTION);
        $this->assertNotNull($first->getCustomProperty(MediaProperties::ARCHIVE_FILE_HASH));

        $details = new \ReflectionMethod(StakeholderArchiveSeeder::class, 'details');
        $fingerprint = new \ReflectionMethod(StakeholderArchiveSeeder::class, 'fingerprint');

        // 1. The archive file was refined since: its fingerprint no longer matches what was imported.
        $first->setCustomProperty(MediaProperties::ARCHIVE_FILE_HASH, 'an-older-file')->save();
        // 2. The archive's wording was corrected since: what is stored is an older import's wording.
        $first->setCustomProperty(MediaProperties::CAPTION, 'An older imported caption');
        $first->setCustomProperty(MediaProperties::ARCHIVE_DETAILS_HASH, $fingerprint->invoke(null, $details->invoke(null, $first->custom_properties)))->save();
        // 3. An editor rewrote the second photo's caption on the site.
        $second->setCustomProperty(MediaProperties::CAPTION, 'An editor\'s own caption')->save();

        $this->seed(StakeholderArchiveSeeder::class);

        $first->refresh();
        $this->assertNotSame('an-older-file', $first->getCustomProperty(MediaProperties::ARCHIVE_FILE_HASH), 'The refined file is put in place');
        $this->assertSame($archiveCaption, $first->getCustomProperty(MediaProperties::CAPTION), 'The corrected wording replaces the older import');
        $this->assertSame('An editor\'s own caption', $second->refresh()->getCustomProperty(MediaProperties::CAPTION), 'An editor\'s wording is kept');
    }

    #[Test]
    public function the_home_page_sections_are_filled_from_the_imported_records(): void
    {
        Storage::fake('public');
        Storage::fake('private');
        Queue::fake();
        app(\App\Services\PageService::class)->install();
        $home = app(\App\Services\PageService::class)->findByKey(\App\Constants\Pages::HOME);
        app(\App\Services\PageService::class)->publishBlocks($home, [
            \App\Constants\PageDefinitions\HomeBlocks::CHAPTER_ITEMS => [],
            \App\Constants\PageDefinitions\HomeBlocks::FIGURES => [],
            \App\Constants\PageDefinitions\HomeBlocks::STORY_CARDS => [],
        ]);

        $this->seed(StakeholderArchiveSeeder::class);

        $live = app(\App\Services\PageService::class)->liveValues($home->refresh());
        $this->assertNotEmpty($live[\App\Constants\PageDefinitions\HomeBlocks::CHAPTER_ITEMS], 'His honours, by decade');
        $this->assertNotEmpty($live[\App\Constants\PageDefinitions\HomeBlocks::FIGURES]);
    }
}
