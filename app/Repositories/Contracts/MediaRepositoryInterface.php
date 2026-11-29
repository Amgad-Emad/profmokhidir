<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Collections\MediaCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * The only place that calls spatie/laravel-medialibrary directly.
 */
interface MediaRepositoryInterface
{
    /** Filter key for searchImages(): collection name. */
    public const string FILTER_COLLECTION = 'collection';

    /** Filter key for searchImages(): MediaTreatment value. */
    public const string FILTER_TREATMENT = 'treatment';

    /** Filter key for searchImages(): owning model class. */
    public const string FILTER_MODEL = 'model';

    /** Filter key for searchImages(): true keeps only images missing a required property. */
    public const string FILTER_INCOMPLETE = 'incomplete';

    /** Filter key for searchImages(): true keeps only images without alt text. */
    public const string FILTER_MISSING_ALT = 'missing_alt';

    /** Filter key for searchImages(): true keeps only images whose record is gone or in the trash. */
    public const string FILTER_UNUSED = 'unused';

    /** Filter key for searchImages(): album id. */
    public const string FILTER_ALBUM = 'album';

    /** Columns searchImages() sorts by. */
    public const array SORT_COLUMNS = ['created_at', 'file_name'];

    public function find(int $id): ?Media;

    public function findOrFail(int $id): Media;

    /**
     * Attach a file to a model's collection. Custom properties are keyed by MediaProperties.
     * $conversionsDisk, when given, is where its conversions and responsive images go, whatever
     * the collection or media-library.conversions_disk_name say.
     *
     * @param  array<string, mixed>  $properties
     */
    public function attach(HasMedia $model, string|UploadedFile $file, string $collection, array $properties = [], ?string $disk = null, bool $preserveOriginal = false, ?string $conversionsDisk = null): Media;

    /**
     * @return MediaCollection<int, Media>
     */
    public function inCollection(HasMedia $model, string $collection): MediaCollection;

    public function first(HasMedia $model, string $collection): ?Media;

    /**
     * @param  array<string, mixed>  $properties
     */
    public function updateProperties(Media $media, array $properties): Media;

    /**
     * Rewrite every stored media item whose translations sit under literal
     * "translations.<locale>.<property>" keys into the nested form. Returns how many changed.
     */
    public function foldTranslationKeys(): int;

    /**
     * Set the archive columns of an album photo (Archive::DECADE, Archive::FEATURED).
     */
    public function updateArchiveFields(Media $media, ?int $decade, bool $featured): Media;

    /**
     * Swap the file of a media row for another, keeping the row itself: its id,
     * owner, collection, order, archive columns and custom properties. The old
     * file and its conversions are deleted and the conversions are made again.
     * Properties are merged in (null forgets one).
     *
     * @param  array<string, mixed>  $properties
     */
    public function replaceFile(Media $media, string|UploadedFile $file, array $properties = []): Media;

    public function delete(Media $media): bool;

    public function clearCollection(HasMedia $model, string $collection): void;

    /**
     * @param  list<int>  $orderedIds
     */
    public function reorder(array $orderedIds): void;

    /**
     * Move a file to another disk (and/or collection) on the same or another model.
     */
    public function moveToDisk(Media $media, HasMedia $model, string $collection, string $disk): Media;

    /**
     * Move a media item's files (the original, its conversions and its responsive images) to
     * another disk, at the same paths, keeping the row itself and so its id (page blocks and
     * the home page's chapters name it). The disk columns are updated and the old files deleted.
     * The move holds a per-item lock (WithheldMedia::LOCK_PREFIX) and works from the row as it
     * is once the lock is taken, so a second move waits for the first and then starts from
     * where the files really are. Nothing happens when the item is already there.
     */
    public function relocate(Media $media, string $disk): Media;

    /**
     * Move the conversions and responsive images a queued job wrote to $writtenTo, a disk the
     * row no longer names (it moved while the job ran), to the disk it does name, and delete
     * them from $writtenTo. Under the same lock as relocate(). Returns how many files moved.
     */
    public function moveStrayConversions(Media $media, string $writtenTo): int;

    /**
     * The conversions marked as generated whose file is not on the item's conversions disk.
     *
     * @return list<string>
     */
    public function missingConversions(Media $media): array;

    /**
     * Mark these conversions as not generated (the pages show the original meanwhile) and make
     * them again, on the disk the row names.
     *
     * @param  list<string>  $conversions
     */
    public function regenerateConversions(Media $media, array $conversions): void;

    /**
     * A model's media in the given collections, read afresh from the database.
     *
     * @param  list<string>  $collections
     * @return \Illuminate\Support\Collection<int, Media>
     */
    public function ownedIn(HasMedia $model, array $collections): \Illuminate\Support\Collection;

    /**
     * Every media item of the given collections per model class, each with its owner as the
     * `model` relation (a record in the trash included, null when it no longer exists).
     *
     * @param  array<class-string, list<string>>  $collections
     * @return \Illuminate\Support\Collection<int, Media>
     */
    public function inCollectionsWithOwners(array $collections): \Illuminate\Support\Collection;

    /**
     * Whether a copy of a media item's directory is left on a disk that does not hold the item
     * (an interrupted move, or a queued conversion that wrote after a move). It is deleted
     * unless $dryRun, once any conversion or responsive image missing from the item's own disk
     * has been copied over from it. Under the same lock as relocate().
     */
    public function removeLeftovers(Media $media, string $disk, bool $dryRun = false): bool;

    /**
     * Where one of a media item's own files is: the original (its file name) or a file under
     * conversions/ or responsive-images/, as the disk holding it and the absolute path. Null
     * for any other path (absolute, with "..", or outside the item's directory) or a missing file.
     *
     * @return array{disk: string, path: string}|null
     */
    public function resolveFile(Media $media, string $path): ?array;

    /**
     * A readable stream of the file's bytes (whatever disk it is on).
     *
     * @return resource
     */
    public function readStream(Media $media);

    /**
     * Every file of a collection that is not on the given disk (for moving them onto it).
     *
     * @return \Illuminate\Support\Collection<int, Media>
     */
    public function filesNotOnDisk(string $collection, string $disk): \Illuminate\Support\Collection;

    /**
     * Hand a media row to another model and collection without touching its
     * files (same disk, same path): one row update, so it can run inside the
     * caller's transaction. Custom properties are merged in.
     *
     * @param  array<string, mixed>  $properties
     */
    public function reassign(Media $media, HasMedia $model, string $collection, array $properties = []): Media;

    /**
     * Number of media rows attached to the given model.
     */
    public function countFor(HasMedia $model): int;

    /**
     * Copy every file of one model (each collection, with its details) onto another. A
     * collection listed in $disks is copied straight onto that disk, its conversions included;
     * any other keeps the original's disk.
     *
     * @param  array<string, string>  $disks  collection => disk
     */
    public function copyAll(HasMedia $from, HasMedia $to, array $disks = []): int;

    /**
     * Every image across the site (the image collections), newest first, for
     * the media library. The term matches file name, alt text and caption;
     * filters use the FILTER_* keys (a collection list matches any of them).
     * `sortBy` is one of SORT_COLUMNS (null: newest first).
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Media>
     */
    public function searchImages(?string $term = null, array $filters = [], int $perPage = 24, ?string $sortBy = null, string $sortDirection = 'desc'): LengthAwarePaginator;

    /**
     * How many images searchImages() would find.
     *
     * @param  array<string, mixed>  $filters
     */
    public function countImages(?string $term = null, array $filters = []): int;

    /**
     * Number of images still missing one of the properties required for publishing.
     */
    public function countIncompleteImages(): int;

    /**
     * Number of images with no alt text.
     */
    public function countMissingAltText(): int;
}
