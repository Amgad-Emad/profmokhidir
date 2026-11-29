<?php

declare(strict_types=1);

namespace App\Services;

use App\Constants\Archive;
use App\Constants\AuditAction;
use App\Constants\ContentTypes;
use App\Constants\Disks;
use App\Constants\Locales;
use App\Constants\MediaCollections;
use App\Constants\MediaConversions;
use App\Constants\MediaProperties;
use App\Constants\MediaTreatment;
use App\Constants\Pages;
use App\Constants\Uploads;
use App\Models\Media as LocalizedMedia;
use App\Models\Page;
use App\Models\PageBlock;
use App\Models\User;
use App\Repositories\Contracts\MediaRepositoryInterface;
use App\Repositories\Contracts\PageRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Collections\MediaCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * All uploads go through here so every file carries the brand's custom
 * properties and lands on the right disk.
 */
class MediaService
{
    public function __construct(
        private readonly MediaRepositoryInterface $media,
        private readonly AuditLogService $audit,
        private readonly PageRepositoryInterface $pages,
        private readonly MediaVisibilityService $visibility,
    ) {}

    /**
     * A file added to a record that is not on the site (a draft, or in the trash) goes straight
     * to the withheld disk (MediaVisibilityService), unless a disk is given. A withheld file's
     * conversions go there too, whatever MEDIA_CONVERSIONS_DISK says.
     *
     * @param  array<string, mixed>  $properties  keyed by MediaProperties
     */
    public function attach(HasMedia $model, string|UploadedFile $file, string $collection, array $properties = [], ?string $disk = null, bool $preserveOriginal = false, ?User $actor = null): Media
    {
        $properties = $this->normaliseProperties($properties) + $this->dimensions($file);
        $disk ??= $model instanceof Model ? $this->visibility->diskFor($model, $collection) : null;

        $media = $this->media->attach($model, $file, $collection, $properties, $disk, $preserveOriginal, $disk === Disks::WITHHELD ? Disks::WITHHELD : null);

        if ($actor !== null) {
            $this->audit->record($actor, AuditAction::MEDIA_UPLOADED, $model instanceof Model ? $model : null, $this->auditMeta($media));
        }

        return $media;
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    public function updateProperties(Media $media, array $properties, ?User $actor = null): Media
    {
        $media = $this->media->updateProperties($media, $this->normaliseProperties($properties));

        if ($actor !== null) {
            $this->audit->record($actor, AuditAction::MEDIA_UPDATED, $media->model, $this->auditMeta($media));
        }

        // The alt text, caption and place show on cached public pages, in both languages.
        $this->flushOwnerCache($media);

        return $media;
    }

    /**
     * Set an album photo's decade override (null: taken from its year) and featured flag.
     */
    public function updateArchiveFields(Media $media, ?int $decade, bool $featured, ?User $actor = null): Media
    {
        if ($decade !== null && ! in_array($decade, Archive::decades(), true)) {
            throw new InvalidArgumentException(sprintf('Unknown decade "%d".', $decade));
        }

        $media = $this->media->updateArchiveFields($media, $decade, $featured);

        if ($actor !== null) {
            $this->audit->record($actor, AuditAction::MEDIA_UPDATED, $media->model, $this->auditMeta($media) + [Archive::DECADE => $decade, Archive::FEATURED => $featured]);
        }

        $this->flushOwnerCache($media);

        return $media;
    }

    /**
     * Put a new file in place of an existing one. Everything else stays: the
     * alt text, caption, place, year and translations, the order, the album
     * cover and archive flags, and the media id (page blocks name it). The new
     * image's size replaces the old one, the WebP conversions are made again
     * and the public pages that show it are refreshed.
     */
    public function replace(Media $media, string|UploadedFile $file, ?User $actor = null): Media
    {
        $dimensions = $this->dimensions($file);
        $properties = $dimensions === [] ? [MediaProperties::WIDTH => null, MediaProperties::HEIGHT => null] : $dimensions;
        $previous = $media->file_name;

        $media = $this->media->replaceFile($media, $file, $properties);

        if ($actor !== null) {
            $this->audit->record($actor, AuditAction::MEDIA_REPLACED, $media->model, $this->auditMeta($media) + ['previous_file_name' => $previous]);
        }

        $this->flushOwnerCache($media);

        return $media;
    }

    /**
     * Validation rules for a file that replaces this one: the same kind of
     * file as the collection holds (an image, a video or a document).
     *
     * @return list<mixed>
     */
    public function replacementRules(Media $media): array
    {
        return match (true) {
            in_array($media->collection_name, MediaCollections::images(), true) => Uploads::imageRules(),
            $media->collection_name === MediaCollections::VIDEO => Uploads::videoRules(),
            default => Uploads::documentRules(),
        };
    }

    /**
     * The file types a replacement may be, for the file picker's accept attribute.
     */
    public function replacementAccept(Media $media): string
    {
        $extensions = match (true) {
            in_array($media->collection_name, MediaCollections::images(), true) => Uploads::IMAGE_EXTENSIONS,
            $media->collection_name === MediaCollections::VIDEO => Uploads::VIDEO_EXTENSIONS,
            default => Uploads::DOCUMENT_EXTENSIONS,
        };

        return '.'.implode(',.', $extensions);
    }

    public function remove(Media $media, ?User $actor = null): bool
    {
        $this->audit->record($actor, AuditAction::MEDIA_DELETED, null, $this->auditMeta($media));
        // Read the owner while the file still names it: its cached pages must stop showing the file.
        $media->loadMissing('model');
        $pages = $this->pagesNaming($media);
        $deleted = $this->media->delete($media);
        $this->flushOwnerCache($media);

        foreach ($pages as $page) {
            app(PageContentService::class)->flush($page->key);
        }

        return $deleted;
    }

    /**
     * The record whose screen and permissions govern a file: its owner, or for
     * an image uploaded in Admin › Pages the page its block belongs to.
     */
    public function ownerFor(Media $media): ?Model
    {
        $owner = $media->model;

        return $owner instanceof PageBlock ? $owner->page : $owner;
    }

    /**
     * The editable pages that show a file they do not own (an album photo
     * chosen for a home page chapter or card), by their admin titles, so a
     * deletion can say what else it takes the photo from.
     *
     * @return list<string>
     */
    public function shownOnPages(Media $media): array
    {
        return array_values(array_map(fn (Page $page): string => __(Pages::get($page->key)['title']), $this->pagesNaming($media)));
    }

    /**
     * @return array<string, Page> keyed by page key
     */
    private function pagesNaming(Media $media): array
    {
        $pages = [];

        foreach ($this->pages->blocksNamingMedia((int) $media->getKey()) as $block) {
            $page = $block->page;

            // The block that owns the file is the file's own page, named as its owner already.
            if ($page !== null && Pages::isValid($page->key) && ! ($media->model instanceof PageBlock && $media->model->is($block))) {
                $pages[$page->key] = $page;
            }
        }

        return $pages;
    }

    public function clear(HasMedia $model, string $collection): void
    {
        $this->media->clearCollection($model, $collection);
    }

    /**
     * @return MediaCollection<int, Media>
     */
    public function inCollection(HasMedia $model, string $collection): MediaCollection
    {
        return $this->media->inCollection($model, $collection);
    }

    public function first(HasMedia $model, string $collection): ?Media
    {
        return $this->media->first($model, $collection);
    }

    /**
     * What makes two media items the same picture, whichever record holds it: an archive file's
     * fingerprint (an album photo and its award copy share it), else the file's name and size.
     */
    public static function pictureKey(Media $media): string
    {
        $fingerprint = $media->getCustomProperty(MediaProperties::ARCHIVE_FILE_HASH);

        return is_string($fingerprint) && $fingerprint !== '' ? 'archive:'.$fingerprint : 'file:'.$media->file_name.'|'.$media->size;
    }

    /**
     * A small image of a collection's first file for an admin table (the 480px
     * WebP once generated, else the original), or null when it holds no image.
     * Give the file itself where the record has a chosen one (an album's cover).
     */
    public function thumbnailUrl(HasMedia $model, string $collection, ?Media $media = null): ?string
    {
        $media ??= $this->first($model, $collection);

        if ($media === null || ! str_starts_with((string) $media->mime_type, 'image/')) {
            return null;
        }

        return $media->hasGeneratedConversion(MediaConversions::SMALL) ? $media->getUrl(MediaConversions::SMALL) : $media->getUrl();
    }

    /**
     * Copy every file of one record onto another (a duplicate).
     */
    public function copyAll(HasMedia $from, HasMedia $to): int
    {
        // Each copy goes straight to the disk the duplicate's own status calls for (a draft's
        // files to the withheld disk), so they and their conversions are never public.
        $copied = $this->media->copyAll($from, $to, $to instanceof Model ? $this->visibility->disksFor($to) : []);

        // A safety net: anything still on the wrong disk is moved.
        if ($to instanceof Model) {
            $this->visibility->sync($to);
        }

        return $copied;
    }

    public function find(int $id): ?Media
    {
        return $this->media->find($id);
    }

    public function findOrFail(int $id): Media
    {
        return $this->media->findOrFail($id);
    }

    /**
     * @param  list<int>  $orderedIds
     */
    public function reorder(array $orderedIds): void
    {
        $this->media->reorder($orderedIds);
    }

    public function moveToDisk(Media $media, HasMedia $model, string $collection, string $disk): Media
    {
        return $this->media->moveToDisk($media, $model, $collection, $disk);
    }

    /**
     * Move a file (with its conversions and responsive images) to another disk in place: the
     * media id stays, so the page blocks and home chapters that name it keep showing it.
     */
    public function relocate(Media $media, string $disk): Media
    {
        return $this->media->relocate($media, $disk);
    }

    /**
     * One of a media item's own files (the original, or conversions/… or responsive-images/…)
     * as its disk and absolute path, or null for any other path.
     *
     * @return array{disk: string, path: string}|null
     */
    public function resolveFile(Media $media, string $path): ?array
    {
        return $this->media->resolveFile($media, $path);
    }

    /**
     * The file's bytes as a response shown in the page, never offered as a download and never
     * cached (the document reader's stream). The given headers replace the media library's own.
     *
     * @param  array<string, string>  $headers
     */
    public function inlineResponse(Media $media, array $headers): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $response = new \Symfony\Component\HttpFoundation\StreamedResponse(function () use ($media): void {
            $stream = $this->media->readStream($media);
            fpassthru($stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, ['Content-Length' => (string) $media->size]);

        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    /**
     * The files of a collection still kept on another disk than the given one.
     *
     * @return \Illuminate\Support\Collection<int, Media>
     */
    public function filesNotOnDisk(string $collection, string $disk): \Illuminate\Support\Collection
    {
        return $this->media->filesNotOnDisk($collection, $disk);
    }

    /**
     * Move a media row onto another model's collection, leaving its files in place.
     *
     * @param  array<string, mixed>  $properties  keyed by MediaProperties
     */
    public function reassign(Media $media, HasMedia $model, string $collection, array $properties = []): Media
    {
        return $this->media->reassign($media, $model, $collection, $this->normaliseProperties($properties));
    }

    /**
     * The editable details of an image for the admin forms: each property in
     * English (never the editor's language) and, under 'translations', the
     * translated alt text, caption and place per language, without fallback.
     *
     * @return array<string, mixed>
     */
    public function details(Media $media): array
    {
        $details = [];

        foreach ([MediaProperties::ALT_TEXT, MediaProperties::CAPTION, MediaProperties::PLACE, MediaProperties::YEAR, MediaProperties::TREATMENT, MediaProperties::CREDIT, MediaProperties::PERMISSIONS_NOTE] as $key) {
            $details[$key] = $media instanceof LocalizedMedia ? $media->getTranslatedProperty($key, Locales::DEFAULT) : $media->getCustomProperty($key);
        }

        foreach (Locales::prefixed() as $locale) {
            foreach ([MediaProperties::ALT_TEXT, MediaProperties::CAPTION, MediaProperties::PLACE] as $key) {
                $details[MediaProperties::TRANSLATIONS][$locale][$key] = $media instanceof LocalizedMedia ? $media->getTranslatedProperty($key, $locale) : null;
            }
        }

        return $details;
    }

    /**
     * Whether an image carries everything the public site needs (alt, caption, place, year).
     *
     * @return list<string> missing property keys
     */
    public function missingForPublishing(Media $media): array
    {
        return $this->blankOf($media, MediaProperties::requiredForPublishing());
    }

    /**
     * Which describing details (alt, caption, place, year) are still empty: a
     * reminder for the media library, never a block.
     *
     * @return list<string> missing property keys
     */
    public function missingDetails(Media $media): array
    {
        return $this->blankOf($media, MediaProperties::details());
    }

    /**
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function blankOf(Media $media, array $keys): array
    {
        // English is what counts, whatever language the editor works in.
        return array_values(array_filter(
            $keys,
            fn (string $key): bool => blank($media instanceof LocalizedMedia ? $media->getTranslatedProperty($key, Locales::DEFAULT) : $media->getCustomProperty($key)),
        ));
    }

    public function isReadyForPublishing(Media $media): bool
    {
        return $this->missingForPublishing($media) === [];
    }

    /**
     * Every image on the site for the media library.
     *
     * @param  array<string, mixed>  $filters  keyed by MediaRepositoryInterface::FILTER_*
     * @return LengthAwarePaginator<int, Media>
     */
    public function library(?string $term = null, array $filters = [], int $perPage = 24, ?string $sortBy = null, string $sortDirection = 'desc'): LengthAwarePaginator
    {
        return $this->media->searchImages($term, $filters, $perPage, $sortBy, $sortDirection);
    }

    /**
     * @param  array<string, mixed>  $filters  keyed by MediaRepositoryInterface::FILTER_*
     */
    public function countLibrary(?string $term = null, array $filters = []): int
    {
        return $this->media->countImages($term, $filters);
    }

    public function countIncompleteImages(): int
    {
        return $this->media->countIncompleteImages();
    }

    public function countMissingAltText(): int
    {
        return $this->media->countMissingAltText();
    }

    /**
     * Where an image is used: the content type and record it belongs to, with
     * a link to that record's admin screen, so editors can see what a deletion
     * would affect.
     *
     * @return array{type: ?string, type_label: string, label: string, collection: string, url: ?string, trashed: bool}
     */
    public function usage(Media $media): array
    {
        $type = ContentTypes::keyForModel((string) $media->model_type);
        /** @var Model|null $owner */
        $owner = $media->model_type && $media->model_id
            ? ($media->model_type)::withoutGlobalScopes()->find($media->model_id)
            : null;

        $typeLabel = $type === null ? class_basename((string) $media->model_type) : __(ContentTypes::get($type)['singular']);
        $label = $owner?->getAttribute('title') ?? $owner?->getAttribute('name') ?? ($owner === null ? __('Not attached to any content') : $typeLabel.' #'.$owner->getKey());
        $trashed = $owner !== null && method_exists($owner, 'trashed') && $owner->trashed();

        $url = null;

        // An image uploaded in Admin › Pages belongs to that page.
        if ($owner instanceof PageBlock && $owner->page !== null && Pages::isValid($owner->page->key)) {
            $typeLabel = __('Page');
            $label = __(Pages::get($owner->page->key)['title']);
            $url = route(Pages::EDIT_ROUTE, [Pages::ROUTE_PARAMETER => $owner->page->key]);
        }

        if ($type !== null && $owner !== null && ! $trashed) {
            $url = $type === ContentTypes::PROFILE
                ? route(ContentTypes::editRoute($type))
                : route(ContentTypes::editRoute($type), [ContentTypes::routeParameter($type) => $owner->getKey()]);
        }

        return [
            'type' => $type,
            'type_label' => $typeLabel,
            'label' => (string) $label,
            'collection' => (string) $media->collection_name,
            'url' => $url,
            'trashed' => $trashed,
        ];
    }

    /**
     * Pixel size of an image upload, so the public site can reserve its space
     * before it loads. Empty for anything that is not an image.
     *
     * @return array<string, int>
     */
    private function dimensions(string|UploadedFile $file): array
    {
        $path = $file instanceof UploadedFile ? $file->getRealPath() : $file;

        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return [];
        }

        $size = @getimagesize($path);

        if (! is_array($size) || (int) $size[0] <= 0 || (int) $size[1] <= 0) {
            return [];
        }

        return [MediaProperties::WIDTH => (int) $size[0], MediaProperties::HEIGHT => (int) $size[1]];
    }

    /**
     * Keep only known property keys and validate the treatment.
     *
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private function normaliseProperties(array $properties): array
    {
        $clean = [];

        // Nested translations (['translations' => ['ar' => ['alt_text' => ...]]]) become their paths.
        if (is_array($properties[MediaProperties::TRANSLATIONS] ?? null)) {
            foreach ($properties[MediaProperties::TRANSLATIONS] as $locale => $translated) {
                foreach (is_array($translated) ? $translated : [] as $property => $value) {
                    $properties[MediaProperties::translationPath((string) $locale, (string) $property)] = $value;
                }
            }

            unset($properties[MediaProperties::TRANSLATIONS]);
        }

        foreach ($properties as $key => $value) {
            if (MediaProperties::isTranslationPath((string) $key)) {
                // Another language's alt text, caption, place or note: a trimmed string, or null to forget it.
                $value = is_string($value) ? trim($value) : $value;
                $clean[$key] = $value === '' ? null : $value;

                continue;
            }

            if (! in_array($key, MediaProperties::all(), true)) {
                throw new InvalidArgumentException(sprintf('Unknown media property "%s".', $key));
            }

            if ($key === MediaProperties::TREATMENT && $value !== null) {
                $value = $value instanceof MediaTreatment ? $value->value : (string) $value;

                if (! MediaTreatment::isValid($value)) {
                    throw new InvalidArgumentException(sprintf('Unknown media treatment "%s".', $value));
                }
            }

            if (in_array($key, [MediaProperties::YEAR, MediaProperties::WIDTH, MediaProperties::HEIGHT], true) && $value !== null) {
                $value = (int) $value;
            }

            if (in_array($key, [MediaProperties::IS_COVER, MediaProperties::ON_TIMELINE], true) && $value !== null) {
                $value = (bool) $value;
            }

            $clean[$key] = is_string($value) ? trim($value) : $value;
        }

        return $clean;
    }

    /**
     * Forget the cached public pages of the record that owns a file: its
     * section (through its content service) or the editable page of a block.
     */
    private function flushOwnerCache(Media $media): void
    {
        $owner = $media->model;

        if ($owner instanceof PageBlock) {
            app(PageContentService::class)->flush($owner->page?->key);

            return;
        }

        $type = ContentTypes::keyForModel((string) $media->model_type);
        $service = $type === null ? null : (ContentTypes::services()[$type] ?? null);

        if ($service !== null) {
            app($service)->flushCache();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function auditMeta(Media $media): array
    {
        return [
            'media_id' => $media->getKey(),
            'file_name' => $media->file_name,
            'collection' => $media->collection_name,
            'model_type' => $media->model_type,
            'model_id' => $media->model_id,
        ];
    }
}
