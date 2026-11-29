<?php

namespace Database\Seeders;

use App\Constants\Uploads;
use App\Constants\DocumentDelivery;
use App\Constants\ContentStatus;
use App\Constants\CvSection;
use App\Constants\Locales;
use App\Constants\MediaProperties;
use App\Constants\MediaTreatment;
use App\Constants\TeachingAccess;
use App\Models\Album;
use App\Models\Award;
use App\Models\CvEntry;
use App\Models\Commentary;
use App\Models\HomeQuote;
use App\Models\OtherItem;
use App\Models\Publication;
use App\Models\TeachingMaterial;
use App\Models\Video;
use App\Services\AbstractContentService;
use App\Services\AlbumService;
use App\Services\AwardService;
use App\Services\CommentaryService;
use App\Services\HomeSectionsImportService;
use App\Services\OtherItemService;
use App\Services\CvEntryService;
use App\Services\HomeQuoteService;
use App\Services\MediaService;
use App\Services\PageService;
use App\Constants\Pages;
use App\Constants\PageDefinitions\HomeBlocks;
use App\Services\ProfileService;
use App\Services\PublicationService;
use App\Services\TeachingMaterialService;
use App\Services\TermTranslationService;
use App\Services\VideoService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use RuntimeException;

/**
 * Imports the stakeholders' archive (database/seeders/archive): the portrait,
 * four photo albums, the awards, the CV entries the certificates establish, the
 * papers, the teaching materials and the videos, each in English and Arabic.
 *
 * Run on its own, after the placeholder dataset or on a live site:
 *   php artisan db:seed --class=StakeholderArchiveSeeder
 *
 * In each section it fills, records still marked "[Placeholder]" are moved to
 * the trash (soft deleted, restorable from the admin).
 *
 * Safe to run again, and to resume: every section is imported in a transaction
 * of its own, and every item is looked up first (trashed ones included, so a
 * deletion is respected) and only added when missing. Each imported file keeps
 * the fingerprint of its archive file and details (MediaProperties::ARCHIVE_*):
 * when the archive holds a refined file or corrected wording, a later run puts
 * it in place, unless an editor changed that file's details on the site since.
 */
class StakeholderArchiveSeeder extends Seeder
{
    /** Where the curated files and the manifest live. */
    public const string ARCHIVE_PATH = __DIR__.'/archive';

    private const string PLACEHOLDER_MARK = '[Placeholder]';

    private string $staging;

    public function __construct(
        private readonly ProfileService $profiles,
        private readonly AlbumService $albums,
        private readonly AwardService $awards,
        private readonly CvEntryService $cvEntries,
        private readonly PublicationService $publications,
        private readonly TeachingMaterialService $materials,
        private readonly VideoService $videos,
        private readonly TermTranslationService $terms,
        private readonly HomeQuoteService $quotes,
        private readonly MediaService $media,
        private readonly PageService $pages,
        private readonly OtherItemService $otherItems,
        private readonly CommentaryService $commentaries,
        private readonly HomeSectionsImportService $homeSections,
    ) {}

    /** The details of an archive photo kept in step with the archive (the rest is the editors' or the site's). */
    private const array DETAILS = [
        MediaProperties::CAPTION, MediaProperties::ALT_TEXT, MediaProperties::PLACE, MediaProperties::YEAR,
        MediaProperties::CREDIT, MediaProperties::TREATMENT,
    ];

    /** @var array<string, int> what this run changed, for the report */
    private array $counts = ['added' => 0, 'refreshed' => 0, 'kept' => 0];

    public function run(): void
    {
        $manifest = self::manifest();

        $this->staging = storage_path('app/archive-import');
        File::ensureDirectoryExists($this->staging);

        try {
            $this->retirePlaceholders();
            $this->section(fn () => $this->importProfile($manifest['profile'], $manifest['portrait']));
            $this->section(fn () => $this->importAlbums($manifest['albums']));
            $this->section(fn () => $this->importAwards($manifest['awards'], $manifest['albums']));
            $this->section(fn () => $this->importCv($manifest['cv'], $manifest['awards']));
            $this->section(fn () => $this->importQuotes($manifest['quotes']));
            $this->section(fn () => $this->importPublications($manifest['publications']));
            $this->section(fn () => $this->importTeaching($manifest['teaching']));
            $this->section(fn () => $this->terms->save($manifest['terms']));
            $this->section(fn () => $this->importVideos($manifest['videos'], $manifest['albums']));
            $this->section(fn () => $this->importOtherItems($manifest['other_items'] ?? []));
            $this->section(fn () => $this->syncPhotoSettings($manifest['albums'], $manifest['portrait']));
            // The home page's chapters, figures and cards, from the records just imported (lists an
            // editor has filled are left as they are).
            $this->homeSections->import();
            $this->introduceHonours();
        } finally {
            File::deleteDirectory($this->staging);
        }

        $this->command?->info(sprintf("The stakeholders' archive is imported: %d added, %d refreshed from the archive, %d kept as editors changed them.",
            $this->counts['added'], $this->counts['refreshed'], $this->counts['kept']));
    }

    /**
     * One section in a transaction of its own: an interrupted run leaves whole sections, and the
     * next run adds what is missing. (Files copied into place are not rolled back; a run again
     * finds them by name.)
     */
    private function section(\Closure $work): void
    {
        DB::transaction($work);
    }

    /**
     * @return array<string, mixed>
     */
    public static function manifest(): array
    {
        return require self::ARCHIVE_PATH.'/manifest.php';
    }

    private function retirePlaceholders(): void
    {
        $sections = [
            [$this->awards, Award::class],
            [$this->albums, Album::class],
            [$this->videos, Video::class],
            [$this->publications, Publication::class],
            [$this->materials, TeachingMaterial::class],
            [$this->cvEntries, CvEntry::class],
            [$this->quotes, HomeQuote::class],
            [$this->commentaries, Commentary::class],
            [$this->otherItems, OtherItem::class],
        ];

        foreach ($sections as [$service, $model]) {
            /** @var AbstractContentService<Model> $service */
            foreach ($model::query()->get() as $record) {
                // The primary column (title or name) carries the mark on every placeholder record.
                if (str_contains((string) $record->getTranslation($record->translatable[0], Locales::DEFAULT), self::PLACEHOLDER_MARK)) {
                    $service->delete($record);
                }
            }
        }
    }

    /**
     * @param  array<string, array<string, string>>  $details  name, title and affiliation in each language
     * @param  array{file: string, properties: array<string, mixed>}  $portrait
     */
    private function importProfile(array $details, array $portrait): void
    {
        // On a new site the profile is created here, published with what the archive establishes;
        // on a site that has one, only what is still empty is filled (an editor's words are kept).
        // The biography and the rest are written in Admin › Pages › About.
        $current = $this->profiles->current();
        $profile = $current === null
            ? $this->profiles->save($details + ['status' => ContentStatus::Published])
            : $this->fillEmpty($current, $details);

        $properties = $portrait['properties'];
        unset($properties[MediaProperties::IS_COVER]);
        $existing = $profile->portrait();

        // No portrait yet, or still the set-up's sample one: the archive's takes its place.
        if ($existing === null || \App\Constants\Placeholders::contains($existing->custom_properties)) {
            $this->profiles->setPortrait($profile, $this->stage($portrait['file']), $this->withFingerprints($portrait['file'], $properties));
            $this->counts['added']++;
        } elseif ($existing->file_name === basename($portrait['file'])) {
            $this->syncArchiveMedia($existing, $portrait['file'], $properties);
            $this->profiles->flushCache();
        }
    }

    /**
     * @param  list<array<string, mixed>>  $albums
     */
    private function importAlbums(array $albums): void
    {
        $existing = Album::withTrashed()->get();

        foreach ($albums as $entry) {
            $album = $existing->first(fn (Album $album): bool => $album->getTranslation('title', Locales::DEFAULT) === $entry['title'][Locales::DEFAULT]);

            if ($album?->trashed()) {
                continue; // an editor deleted it: respected
            }

            if ($album === null) {
                $album = $this->albums->create([
                    'title' => $entry['title'],
                    'description' => $entry['description'],
                    'status' => ContentStatus::Published,
                ]);
                $this->counts['added']++;
            }

            $photos = collect($album->photos())->keyBy(fn (Media $photo): string => (string) $photo->file_name);

            foreach ($entry['photos'] as $photo) {
                $stored = $photos[basename($photo['file'])] ?? null;

                if ($stored === null) {
                    $this->albums->addPhoto($album, $this->source($photo['file']), $this->withFingerprints($photo['file'], $photo['properties']), preserveOriginal: true);
                    $this->counts['added']++;
                } else {
                    $this->syncArchiveMedia($stored, $photo['file'], $photo['properties']);
                }
            }
        }

        $this->albums->flushCache();
    }

    /**
     * @param  list<array<string, mixed>>  $awards
     * @param  list<array<string, mixed>>  $albums  where the award photographs are described
     */
    private function importAwards(array $awards, array $albums): void
    {
        $existing = Award::withTrashed()->get()->map(fn (Award $award): string => (string) $award->getTranslation('name', Locales::DEFAULT))->all();

        foreach ($awards as $award) {
            if (in_array($award['name'][Locales::DEFAULT], $existing, true)) {
                continue;
            }

            $this->awards->create([
                'name' => $award['name'],
                'organisation' => $award['organisation'] ?? null,
                'year' => $award['year'],
                'description' => $award['description'] ?? null,
                'status' => ContentStatus::Published,
            ]);
            $this->counts['added']++;
        }

        $this->attachAwardImages($awards, $albums);
    }

    /**
     * Give each award its photographs (the certificate, medal or shield) from the
     * honours album's descriptions. An award that already has images, which an
     * editor may have chosen, is left alone, so this is safe to run again.
     *
     * @param  list<array<string, mixed>>  $awards
     * @param  list<array<string, mixed>>  $albums
     * @return int how many awards were given images
     */
    private function attachAwardImages(array $awards, array $albums): int
    {
        $photos = $this->photosByFile($albums);
        $existing = Award::query()->get()->keyBy(fn (Award $award): string => (string) $award->getTranslation('name', Locales::DEFAULT));
        $given = 0;

        foreach ($awards as $entry) {
            $award = $existing[$entry['name'][Locales::DEFAULT]] ?? null;

            if ($award === null || ($entry['images'] ?? []) === []) {
                continue;
            }

            $images = $this->awards->images($award)->keyBy(fn (Media $image): string => (string) $image->file_name);

            if ($images->isNotEmpty()) {
                // Images an editor chose are left alone; the archive's own are kept in step with it.
                foreach ($entry['images'] as $file) {
                    $photo = $photos[$file] ?? null;

                    if ($photo !== null && isset($images[$file])) {
                        $properties = $photo['properties'];
                        unset($properties[MediaProperties::IS_COVER], $properties[MediaProperties::ON_TIMELINE]);
                        $this->syncArchiveMedia($images[$file], $photo['file'], $properties);
                    }
                }

                continue;
            }

            foreach ($entry['images'] as $file) {
                $photo = $photos[$file] ?? throw new RuntimeException("No album photo describes the award image {$file}.");
                $properties = $photo['properties'];
                unset($properties[MediaProperties::IS_COVER], $properties[MediaProperties::ON_TIMELINE]);

                $this->awards->addImage($award, $this->source($photo['file']), $this->withFingerprints($photo['file'], $properties), preserveOriginal: true);
            }

            $given++;
            $this->counts['added']++;
        }

        return $given;
    }

    /**
     * Every album photo's manifest entry, by file name.
     *
     * @param  list<array<string, mixed>>  $albums
     * @return array<string, array<string, mixed>>
     */
    private function photosByFile(array $albums): array
    {
        $photos = [];

        foreach ($albums as $album) {
            foreach ($album['photos'] as $photo) {
                $photos[basename($photo['file'])] = $photo;
            }
        }

        return $photos;
    }

    /**
     * @param  list<array{0: CvSection, 1: array<string, string>, 2: array<string, string>|null, 3: array<string, string>|null, 4: int|null, 5: int|null}>  $entries
     * @param  list<array<string, mixed>>  $awards
     * @return int how many entries were added
     */
    private function importCv(array $entries, array $awards): int
    {
        // His honours belong to the record too: each award is an achievement in the year it was given.
        foreach ($awards as $award) {
            $entries[] = [CvSection::Achievement, $award['name'], $award['organisation'] ?? null, null, $award['year'], $award['year']];
        }

        // Entries already on the site (trashed included, so a deletion is respected) are skipped.
        $existing = CvEntry::withTrashed()->get()
            ->map(fn (CvEntry $entry): string => $entry->section->value.'|'.$entry->getTranslation('title', Locales::DEFAULT))->all();
        $added = 0;

        foreach ($entries as [$section, $title, $organisation, $description, $start, $end]) {
            if (in_array($section->value.'|'.$title[Locales::DEFAULT], $existing, true)) {
                continue;
            }

            $added++;
            $this->cvEntries->create([
                'section' => $section,
                'title' => $title,
                'organisation' => $organisation,
                'role_description' => $description,
                'start_year' => $start,
                'end_year' => $end,
                'status' => ContentStatus::Published,
            ]);
        }

        return $added;
    }

    /**
     * @param  list<array{quote: array<string, string>, attribution: array<string, string>}>  $quotes
     */
    private function importQuotes(array $quotes): void
    {
        $existing = HomeQuote::withTrashed()->get()->map(fn (HomeQuote $quote): string => (string) $quote->getTranslation('quote', Locales::DEFAULT))->all();

        foreach ($quotes as $quote) {
            if (in_array($quote['quote'][Locales::DEFAULT], $existing, true)) {
                continue;
            }

            $this->counts['added']++;
            $this->quotes->create([
                'quote' => $quote['quote'],
                'attribution' => $quote['attribution'],
                'status' => ContentStatus::Published,
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $papers
     * @return int how many works were added
     */
    private function importPublications(array $papers): int
    {
        // A work already on the site (trashed included, so a deletion is respected) is skipped.
        $existing = Publication::withTrashed()->get()->map(fn (Publication $publication): string => (string) $publication->getTranslation('title', Locales::DEFAULT))->all();
        $added = 0;

        foreach ($papers as $paper) {
            if (in_array($paper['title'][Locales::DEFAULT], $existing, true)) {
                continue;
            }

            $added++;
            $publication = $this->publications->create([
                'type' => $paper['type'],
                'title' => $paper['title'],
                'authors' => $paper['authors'] ?? 'Mohamed Osman Khidir',
                'year' => $paper['year'] ?? null,
                'venue_publisher' => $paper['venue_publisher'] ?? null,
                'abstract' => $paper['abstract'] ?? null,
                // The archive's papers are PDFs: read on the site only, never offered as a file.
                'delivery' => self::deliveryFor($paper['file'] ?? null),
                'status' => ContentStatus::Published,
            ]);

            if (isset($paper['file'])) {
                $this->publications->attachFile($publication, $this->stage($paper['file']));
            }
        }

        return $added;
    }

    /**
     * A PDF is read on the site only; anything else (or no file) is a download.
     */
    private static function deliveryFor(?string $file): DocumentDelivery
    {
        return $file !== null && in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), Uploads::VIEW_ONLY_EXTENSIONS, true)
            ? DocumentDelivery::ViewOnly
            : DocumentDelivery::Download;
    }

    /**
     * @param  array{courses: array<string, array<string, string>>, materials: list<array<int, mixed>>, access: TeachingAccess}  $teaching
     */
    private function importTeaching(array $teaching): void
    {
        $existing = TeachingMaterial::withTrashed()->get()
            ->map(fn (TeachingMaterial $material): string => $material->course.'|'.$material->getTranslation('title', Locales::DEFAULT))->all();

        foreach ($teaching['materials'] as [$course, $topic, $type, $title, $description, $file, $date]) {
            if (in_array($course.'|'.$title[Locales::DEFAULT], $existing, true)) {
                continue;
            }

            $this->counts['added']++;
            $material = $this->materials->create([
                'title' => $title,
                'course' => $course,
                'course_description' => $teaching['courses'][$course] ?? null,
                'topic' => $topic,
                'type' => $type,
                'description' => $description,
                'material_date' => $date,
                'access' => $teaching['access'],
                'delivery' => self::deliveryFor($file),
                'status' => ContentStatus::Published,
            ]);

            $this->materials->attachFile($material, $this->stage('documents/'.$file));
        }
    }

    /**
     * @param  list<array<string, mixed>>  $videos
     * @param  list<array<string, mixed>>  $albums  where the poster images are described
     * @return int how many recordings were added; one that already exists (trashed included) is skipped
     */
    private function importVideos(array $videos, array $albums): int
    {
        $existing = Video::withTrashed()->get()->map(fn (Video $video): string => (string) $video->getTranslation('title', Locales::DEFAULT))->all();
        $videos = array_values(array_filter($videos, fn (array $entry): bool => ! in_array($entry['title'][Locales::DEFAULT], $existing, true)));
        $photos = $this->photosByFile($albums);

        foreach ($videos as $entry) {
            $location = $entry['location'];

            $video = $this->videos->create([
                'title' => $entry['title'],
                'date' => $entry['date'],
                'event' => $entry['event'],
                'location' => $location === null ? null : [Locales::DEFAULT => $location[0], Locales::AR => $location[1]],
                'description' => $entry['description'],
                'provider' => $entry['provider'],
                'media_url' => $entry['url'] ?? null,
                'is_featured' => $entry['is_featured'] ?? false,
                'status' => ContentStatus::Published,
            ]);

            if (isset($entry['file'])) {
                $this->videos->setVideoFile($video, $this->stage($entry['file']));
            }

            $poster = $photos[$entry['thumbnail']] ?? throw new RuntimeException("No album photo describes the poster {$entry['thumbnail']}.");
            $properties = $poster['properties'];
            unset($properties[MediaProperties::IS_COVER]);

            $this->videos->setThumbnail($video, $this->stage($poster['file']), $properties);
        }

        return count($videos);
    }

    /**
     * On a site imported earlier: offer the manifest's award photos to the home
     * timeline and give the portrait (and its album copy) its crop focus.
     * Other photo details, which editors may have changed, are left alone.
     *
     * @param  list<array<string, mixed>>  $albums
     * @param  array{file: string, properties: array<string, mixed>}  $portrait
     */
    private function syncPhotoSettings(array $albums, array $portrait): int
    {
        $wanted = [];

        foreach ($albums as $album) {
            foreach ($album['photos'] as $photo) {
                $wanted[basename($photo['file'])] = array_intersect_key($photo['properties'], array_flip([MediaProperties::ON_TIMELINE, MediaProperties::FOCUS_X, MediaProperties::FOCUS_Y]));
            }
        }

        $updated = 0;

        foreach (Album::query()->get() as $album) {
            foreach ($album->photos() as $photo) {
                $settings = $wanted[$photo->file_name] ?? [];

                if (! empty($settings[MediaProperties::ON_TIMELINE]) && ! $photo->getCustomProperty(MediaProperties::ON_TIMELINE, false)) {
                    $this->albums->setOnTimeline($album, $photo, true);
                    $updated++;
                }

                $focus = array_intersect_key($settings, array_flip([MediaProperties::FOCUS_X, MediaProperties::FOCUS_Y]));

                if ($focus !== [] && $photo->getCustomProperty(MediaProperties::FOCUS_Y) === null) {
                    $this->media->updateProperties($photo, $focus);
                    $updated++;
                }
            }
        }

        $current = $this->profiles->current()?->portrait();
        $focus = array_intersect_key($portrait['properties'], array_flip([MediaProperties::FOCUS_X, MediaProperties::FOCUS_Y]));

        if ($current !== null && $current->file_name === basename($portrait['file']) && $focus !== [] && $current->getCustomProperty(MediaProperties::FOCUS_Y) === null) {
            $this->media->updateProperties($current, $focus);
            $this->profiles->flushCache();
            $updated++;
        }

        $this->albums->flushCache();

        return $updated;
    }

    /**
     * The home page's "A life in chapters" now lists his honours: its stored
     * introduction is updated when it is still the original wording and the
     * page has no unpublished draft (an editor's own wording is kept).
     */
    private function introduceHonours(): int
    {
        $page = $this->pages->findByKey(Pages::HOME);

        if ($page === null || ! $page->isPublished() || $this->pages->hasDraft($page)
            || ($this->pages->liveValues($page)['chapters_intro'] ?? null) !== HomeBlocks::CHAPTERS_INTRO_BEFORE_HONOURS) {
            return 0;
        }

        $this->pages->publish($page, ['chapters_intro' => HomeBlocks::CHAPTERS_INTRO], null, ['chapters_intro' => __(HomeBlocks::CHAPTERS_INTRO, [], Locales::AR)]);

        return 1;
    }

    /**
     * "Other Information" items the archive holds (the notices of his passing), with their images.
     * An item that exists (trashed included) is not added again; its archive images are kept in step.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function importOtherItems(array $items): void
    {
        $existing = OtherItem::withTrashed()->get()->keyBy(fn (OtherItem $item): string => (string) $item->getTranslation('title', Locales::DEFAULT));

        foreach ($items as $entry) {
            $item = $existing[$entry['title'][Locales::DEFAULT]] ?? null;

            if ($item?->trashed()) {
                continue;
            }

            if ($item === null) {
                $item = $this->otherItems->create([
                    'title' => $entry['title'],
                    'summary' => $entry['summary'] ?? null,
                    'body' => $entry['body'] ?? null,
                    'category' => $entry['category'] ?? null,
                    'item_type' => $entry['item_type'] ?? null,
                    'date' => $entry['date'] ?? null,
                    'status' => ContentStatus::Published,
                ]);
                $this->counts['added']++;
            }

            $images = $this->media->inCollection($item, \App\Constants\MediaCollections::MEDIA)->keyBy(fn (Media $image): string => (string) $image->file_name);

            foreach ($entry['images'] ?? [] as $image) {
                $stored = $images[basename($image['file'])] ?? null;

                if ($stored === null) {
                    $this->otherItems->addMedia($item, $this->stage($image['file']), $this->withFingerprints($image['file'], $image['properties']));
                    $this->counts['added']++;
                } else {
                    $this->syncArchiveMedia($stored, $image['file'], $image['properties']);
                }
            }
        }

        $this->otherItems->flushCache();
    }

    /**
     * Keep an imported file in step with the archive: a changed archive file (a refined scan) is
     * put in its place, and changed archive wording replaces the details, unless an editor has
     * changed those details on the site since they were imported (their wording is kept).
     *
     * @param  array<string, mixed>  $properties  the archive's details for it
     */
    private function syncArchiveMedia(Media $media, string $file, array $properties): void
    {
        $fileHash = self::fileFingerprint($file);

        if ($media->getCustomProperty(MediaProperties::ARCHIVE_FILE_HASH) !== $fileHash) {
            $this->media->replace($media->refresh(), $this->stage($file));
            $this->media->updateProperties($media->refresh(), [MediaProperties::ARCHIVE_FILE_HASH => $fileHash]);
            $this->counts['refreshed']++;
        }

        $wanted = self::details($properties);
        $wantedHash = self::fingerprint($wanted);
        $storedHash = $media->refresh()->getCustomProperty(MediaProperties::ARCHIVE_DETAILS_HASH);

        if ($storedHash === $wantedHash) {
            return;
        }

        // Details last set by an import (or imported before fingerprints existed) follow the archive;
        // details an editor has changed since are theirs.
        if ($storedHash !== null && $storedHash !== self::fingerprint(self::details($media->custom_properties))) {
            $this->counts['kept']++;

            return;
        }

        $this->media->updateProperties($media, [...$wanted, MediaProperties::ARCHIVE_DETAILS_HASH => $wantedHash]);
        $this->counts['refreshed']++;
    }

    /**
     * The archive's details with its fingerprints, for a file added now.
     *
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private function withFingerprints(string $file, array $properties): array
    {
        return [
            ...$properties,
            MediaProperties::ARCHIVE_FILE_HASH => self::fileFingerprint($file),
            MediaProperties::ARCHIVE_DETAILS_HASH => self::fingerprint(self::details($properties)),
        ];
    }

    /**
     * The details kept in step with the archive, every one present (null where the archive has
     * none, so wording the archive dropped is dropped from the site too), translations as paths.
     *
     * @param  array<string, mixed>  $properties  manifest properties or a media item's custom properties
     * @return array<string, mixed>
     */
    private static function details(array $properties): array
    {
        $details = [];

        foreach (self::DETAILS as $key) {
            $value = $properties[$key] ?? null;
            $details[$key] = $value === '' ? null : $value;
        }

        // Album, award, video and Other Information images are saved as archive photographs unless
        // the archive says otherwise; fingerprint what is stored, so an untouched image reads as untouched.
        $details[MediaProperties::TREATMENT] ??= MediaTreatment::Archive->value;

        foreach (Locales::prefixed() as $locale) {
            foreach (MediaProperties::translatable() as $key) {
                $value = $properties[MediaProperties::TRANSLATIONS][$locale][$key] ?? null;
                $details[MediaProperties::translationPath($locale, $key)] = $value === '' ? null : $value;
            }
        }

        return $details;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private static function fingerprint(array $details): string
    {
        ksort($details);

        return sha1((string) json_encode(array_map(fn (mixed $value): mixed => is_int($value) ? (string) $value : $value, $details), JSON_UNESCAPED_UNICODE));
    }

    private static function fileFingerprint(string $relative): string
    {
        return (string) sha1_file(self::ARCHIVE_PATH.'/'.$relative);
    }

    /**
     * Fill the profile's empty columns from the archive (per language); filled ones are kept.
     *
     * @param  array<string, array<string, string>>  $details
     */
    private function fillEmpty(\App\Models\Profile $profile, array $details): \App\Models\Profile
    {
        $fill = [];

        foreach ($details as $column => $languages) {
            foreach ($languages as $locale => $value) {
                if (blank($profile->getTranslation($column, $locale, false))) {
                    $fill[$column] = [...($fill[$column] ?? $profile->getTranslations($column)), $locale => $value];
                }
            }
        }

        return $fill === [] ? $profile : $this->profiles->save($fill);
    }

    /**
     * The archive file's path; it must exist.
     */
    private function source(string $relative): string
    {
        $path = self::ARCHIVE_PATH.'/'.$relative;

        if (! is_file($path)) {
            throw new RuntimeException("Archive file missing: {$relative}");
        }

        return $path;
    }

    /**
     * A copy of the archive file, under its own name, for the media library to
     * move into place (the archive itself is never touched).
     */
    private function stage(string $relative): string
    {
        $copy = $this->staging.'/'.basename($relative);
        File::copy($this->source($relative), $copy);

        return $copy;
    }
}
