<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Constants\Archive;
use App\Constants\ContentTypes;
use App\Constants\Locales;
use App\Constants\MediaCollections;
use App\Constants\MediaProperties;
use App\Constants\WithheldMedia;
use App\Models\Album;
use App\Models\Media as LocalizedMedia;
use App\Repositories\Contracts\MediaRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Exceptions\InvalidConversion;
use Spatie\MediaLibrary\MediaCollections\FileAdder;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Collections\MediaCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\File;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;

final class SpatieMediaRepository implements MediaRepositoryInterface
{
    public function find(int $id): ?Media
    {
        return LocalizedMedia::query()->find($id);
    }

    public function findOrFail(int $id): Media
    {
        return LocalizedMedia::query()->findOrFail($id);
    }

    public function attach(HasMedia $model, string|UploadedFile $file, string $collection, array $properties = [], ?string $disk = null, bool $preserveOriginal = false, ?string $conversionsDisk = null): Media
    {
        $adder = $model->addMedia($file)
            ->preservingOriginal($preserveOriginal)
            ->withCustomProperties($properties);

        if ($conversionsDisk !== null) {
            $adder->storingConversionsOnDisk($conversionsDisk);
        }

        return $adder->toMediaCollection($collection, $disk ?? '');
    }

    public function inCollection(HasMedia $model, string $collection): MediaCollection
    {
        return $model->getMedia($collection);
    }

    public function first(HasMedia $model, string $collection): ?Media
    {
        return $model->getFirstMedia($collection);
    }

    public function updateProperties(Media $media, array $properties): Media
    {
        foreach ($properties as $key => $value) {
            if ($value === null) {
                $media->forgetCustomProperty($key);

                continue;
            }

            $media->setCustomProperty($key, $value);
        }

        $media->save();

        return $media;
    }

    public function foldTranslationKeys(): int
    {
        $changed = 0;

        LocalizedMedia::query()->where('custom_properties', 'like', '%"'.MediaProperties::TRANSLATIONS.'.%')->lazyById()->each(function (LocalizedMedia $media) use (&$changed): void {
            $folded = LocalizedMedia::foldTranslationKeys((array) $media->custom_properties);

            if ($folded !== $media->custom_properties) {
                $media->custom_properties = $folded;
                $media->save();
                $changed++;
            }
        });

        return $changed;
    }

    public function updateArchiveFields(Media $media, ?int $decade, bool $featured): Media
    {
        $media->forceFill([Archive::DECADE => $decade, Archive::FEATURED => $featured])->save();

        return $media;
    }

    public function replaceFile(Media $media, string|UploadedFile $file, array $properties = []): Media
    {
        // Under the item's move lock, on its current disk: a publish or unpublish moving the same
        // item at the same moment must not leave the new file on the disk the row no longer names.
        return $this->locked($media, function () use ($media, $file, $properties): Media {
            $this->reread($media);

            return $this->replaceFileNow($media, $file, $properties);
        });
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function replaceFileNow(Media $media, string|UploadedFile $file, array $properties): Media
    {
        $path = $file instanceof UploadedFile ? (string) $file->getRealPath() : $file;
        $originalName = $file instanceof UploadedFile ? $file->getClientOriginalName() : basename($file);
        $fileName = app(FileAdder::class)->defaultSanitizer($originalName);
        $filesystem = app(Filesystem::class);

        // The new file goes into the same directory (the path follows the media id), so clear it first.
        $filesystem->removeAllFiles($media);

        $media->forceFill([
            'name' => pathinfo($originalName, PATHINFO_FILENAME),
            'file_name' => $fileName,
            'mime_type' => File::getMimeType($path),
            'size' => (int) filesize($path),
            'generated_conversions' => [],
            'responsive_images' => [],
        ]);

        foreach ($properties as $key => $value) {
            $value === null ? $media->forgetCustomProperty($key) : $media->setCustomProperty($key, $value);
        }

        $media->save();

        // Copies the file in and queues the WebP conversions again.
        $filesystem->add($path, $media, $fileName);

        return $media->refresh();
    }

    public function delete(Media $media): bool
    {
        return (bool) $media->delete();
    }

    public function clearCollection(HasMedia $model, string $collection): void
    {
        $model->clearMediaCollection($collection);
    }

    public function reorder(array $orderedIds): void
    {
        Media::setNewOrder($orderedIds);
    }

    public function moveToDisk(Media $media, HasMedia $model, string $collection, string $disk): Media
    {
        return $media->move($model, $collection, $disk);
    }

    public function relocate(Media $media, string $disk): Media
    {
        return $this->locked($media, fn (): Media => $this->relocateNow($media, $disk));
    }

    /**
     * relocate() itself, with the lock held.
     */
    private function relocateNow(Media $media, string $disk): Media
    {
        // Another move may have run while this one waited: start from the row as it is now.
        if (! $this->reread($media)) {
            return $media;
        }

        $from = (string) $media->disk;
        $conversionsFrom = (string) ($media->conversions_disk ?: $from);

        if ($from === $disk && $conversionsFrom === $disk) {
            return $media;
        }

        $paths = PathGeneratorFactory::create($media);
        $original = $paths->getPath($media).$media->file_name;
        // [disk, path] of every file: the original, then the conversions and responsive images.
        $files = [[$from, $original]];

        foreach ([$paths->getPathForConversions($media), $paths->getPathForResponsiveImages($media)] as $directory) {
            foreach (Storage::disk($conversionsFrom)->allFiles($directory) as $file) {
                $files[] = [$conversionsFrom, $file];
            }
        }

        foreach ($files as [$source, $path]) {
            if ($source === $disk || ! Storage::disk($source)->exists($path)) {
                continue;
            }

            $this->copyFile($media, $source, $disk, $path);
        }

        $media->forceFill(['disk' => $disk, 'conversions_disk' => $disk])->save();

        // Only now, with the copies in place and the row pointing at them, do the old files go.
        foreach (array_unique([$from, $conversionsFrom]) as $old) {
            if ($old !== $disk) {
                $this->deleteDirectory($media, $old);
            }
        }

        return $media;
    }

    public function moveStrayConversions(Media $media, string $writtenTo): int
    {
        return $this->locked($media, function () use ($media, $writtenTo): int {
            if (! $this->reread($media)) {
                return 0;
            }

            $disk = (string) ($media->conversions_disk ?: $media->disk);

            if ($disk === $writtenTo) {
                return 0;
            }

            $moved = 0;

            foreach ($this->derivedFiles($media, $writtenTo) as $path) {
                $this->copyFile($media, $writtenTo, $disk, $path);
                Storage::disk($writtenTo)->delete($path);
                $moved++;
            }

            // Nothing of the item belongs on that disk any more (not even its original).
            if ($writtenTo !== (string) $media->disk) {
                $this->deleteDirectory($media, $writtenTo);
            }

            return $moved;
        });
    }

    public function missingConversions(Media $media): array
    {
        $disk = Storage::disk((string) ($media->conversions_disk ?: $media->disk));
        $missing = [];

        foreach ($media->getGeneratedConversions() as $name => $generated) {
            if ($generated !== true) {
                continue;
            }

            try {
                $path = $media->getPathRelativeToRoot((string) $name);
            } catch (InvalidConversion) {
                // A conversion the model no longer registers: nothing shows it.
                continue;
            }

            if (! $disk->exists($path)) {
                $missing[] = (string) $name;
            }
        }

        return $missing;
    }

    public function regenerateConversions(Media $media, array $conversions): void
    {
        if ($conversions === []) {
            return;
        }

        foreach ($conversions as $name) {
            $media->markAsConversionNotGenerated($name);
        }

        app(FileManipulator::class)->createDerivedFiles($media, $conversions);
    }

    public function ownedIn(HasMedia $model, array $collections): \Illuminate\Support\Collection
    {
        /** @var Model&HasMedia $model */
        return LocalizedMedia::query()
            ->where('model_type', $model->getMorphClass())
            ->where('model_id', $model->getKey())
            ->whereIn('collection_name', $collections)
            ->orderBy('id')
            ->get()
            ->each(fn (Media $media) => $media->setRelation('model', $model));
    }

    public function inCollectionsWithOwners(array $collections): \Illuminate\Support\Collection
    {
        $found = collect();

        foreach ($collections as $class => $names) {
            /** @var Model $owner */
            $owner = new $class;
            $query = $class::query();
            $owners = in_array(\Illuminate\Database\Eloquent\SoftDeletes::class, class_uses_recursive($class), true) ? $query->withTrashed() : $query;

            $media = LocalizedMedia::query()->where('model_type', $owner->getMorphClass())->whereIn('collection_name', $names)->orderBy('id')->get();
            $records = (clone $owners)->whereIn($owner->getKeyName(), $media->pluck('model_id')->unique()->all())->get()->keyBy($owner->getKeyName());

            foreach ($media as $item) {
                $item->setRelation('model', $records->get($item->model_id));
                $found->push($item);
            }
        }

        return $found;
    }

    public function removeLeftovers(Media $media, string $disk, bool $dryRun = false): bool
    {
        return $this->locked($media, function () use ($media, $disk, $dryRun): bool {
            // A move may have run since the item was read: the disk it left may now be its own.
            if (! $this->reread($media) || in_array($disk, [(string) $media->disk, (string) ($media->conversions_disk ?: $media->disk)], true)) {
                return false;
            }

            $directory = rtrim(PathGeneratorFactory::create($media)->getPath($media), '/');

            if (! Storage::disk($disk)->directoryExists($directory) && ! Storage::disk($disk)->exists($directory.'/'.$media->file_name)) {
                return false;
            }

            if (! $dryRun) {
                // A conversion a queued job wrote there after a move may be its only copy.
                $own = (string) ($media->conversions_disk ?: $media->disk);

                foreach ($this->derivedFiles($media, $disk) as $path) {
                    if (! Storage::disk($own)->exists($path)) {
                        $this->copyFile($media, $disk, $own, $path);
                    }
                }

                // Nor is the original ever deleted where it is the only copy (a replacement written
                // during a move): it is carried to the item's own disk first.
                $original = $directory.'/'.$media->file_name;

                if (Storage::disk($disk)->exists($original) && ! Storage::disk((string) $media->disk)->exists($original)) {
                    $this->copyFile($media, $disk, (string) $media->disk, $original);
                }

                $this->deleteDirectory($media, $disk);
            }

            return true;
        });
    }

    public function resolveFile(Media $media, string $path): ?array
    {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/') || str_contains($path, ':')) {
            return null;
        }

        $segments = explode('/', $path);

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        $paths = PathGeneratorFactory::create($media);

        if (count($segments) === 1) {
            // The original: its stored name only.
            if ($path !== (string) $media->file_name) {
                return null;
            }

            [$disk, $directory, $name] = [(string) $media->disk, $paths->getPath($media), $path];
        } elseif (count($segments) === 2 && in_array($segments[0], WithheldMedia::SUBDIRECTORIES, true)) {
            $directory = $segments[0] === 'conversions' ? $paths->getPathForConversions($media) : $paths->getPathForResponsiveImages($media);
            [$disk, $name] = [(string) ($media->conversions_disk ?: $media->disk), $segments[1]];
        } else {
            return null;
        }

        $filesystem = Storage::disk($disk);
        $root = realpath($filesystem->path($directory));
        $file = realpath($filesystem->path($directory.$name));

        // Strictly inside the item's own directory, and a file.
        if ($root === false || $file === false || ! str_starts_with($file, $root.DIRECTORY_SEPARATOR) || ! is_file($file)) {
            return null;
        }

        return ['disk' => $disk, 'path' => $file];
    }

    /**
     * Run $callback holding the item's move lock (WithheldMedia::LOCK_PREFIX), waiting up to
     * WithheldMedia::LOCK_WAIT_SECONDS for another move to finish (LockTimeoutException after).
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $callback
     * @return TResult
     */
    private function locked(Media $media, \Closure $callback): mixed
    {
        return Cache::lock(WithheldMedia::LOCK_PREFIX.$media->getKey(), WithheldMedia::LOCK_SECONDS)
            ->block(WithheldMedia::LOCK_WAIT_SECONDS, $callback);
    }

    /**
     * Load the row's current columns into $media (another request may have moved it). False
     * when the row is gone.
     */
    private function reread(Media $media): bool
    {
        $current = $media->newQuery()->whereKey($media->getKey())->first();

        if ($current === null) {
            return false;
        }

        $media->setRawAttributes($current->getAttributes(), true);

        return true;
    }

    /**
     * Every conversion and responsive image of a media item found on a disk.
     *
     * @return list<string>
     */
    private function derivedFiles(Media $media, string $disk): array
    {
        $paths = PathGeneratorFactory::create($media);
        $files = [];

        foreach ([$paths->getPathForConversions($media), $paths->getPathForResponsiveImages($media)] as $directory) {
            array_push($files, ...Storage::disk($disk)->allFiles($directory));
        }

        return $files;
    }

    /**
     * Copy one file to the same path on another disk; the read stream is closed whatever happens.
     */
    private function copyFile(Media $media, string $from, string $to, string $path): void
    {
        $stream = Storage::disk($from)->readStream($path);

        try {
            if (! is_resource($stream) || ! Storage::disk($to)->writeStream($path, $stream)) {
                throw new \RuntimeException(sprintf('Media %d: could not copy "%s" to the %s disk.', $media->getKey(), $path, $to));
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Delete a media item's whole directory (original, conversions, responsive images) on a disk.
     */
    private function deleteDirectory(Media $media, string $disk): void
    {
        $directory = rtrim(PathGeneratorFactory::create($media)->getPath($media), '/');

        if ($directory !== '') {
            Storage::disk($disk)->deleteDirectory($directory);
        }
    }

    public function readStream(Media $media)
    {
        return $media->stream();
    }

    public function filesNotOnDisk(string $collection, string $disk): \Illuminate\Support\Collection
    {
        $files = Media::query()->where('collection_name', $collection)->where('disk', '!=', $disk)->orderBy('id')->get();

        // Each file with its owner, records in the trash included (their files must move too).
        foreach ($files as $file) {
            $class = (string) $file->model_type;
            $owner = null;

            if (class_exists($class)) {
                $query = $class::query();
                $owner = (in_array(\Illuminate\Database\Eloquent\SoftDeletes::class, class_uses_recursive($class), true) ? $query->withTrashed() : $query)->find($file->model_id);
            }

            $file->setRelation('model', $owner);
        }

        return $files;
    }

    public function reassign(Media $media, HasMedia $model, string $collection, array $properties = []): Media
    {
        /** @var Model&HasMedia $model */
        $media->forceFill([
            'model_type' => $model->getMorphClass(),
            'model_id' => $model->getKey(),
            'collection_name' => $collection,
        ]);

        foreach ($properties as $key => $value) {
            $media->setCustomProperty($key, $value);
        }

        $media->save();

        return $media;
    }

    public function countFor(HasMedia $model): int
    {
        return $model->media()->count();
    }

    public function copyAll(HasMedia $from, HasMedia $to, array $disks = []): int
    {
        /** @var Model&HasMedia $from */
        $copied = 0;

        foreach ($from->media()->orderBy('order_column')->get() as $media) {
            $disk = $disks[$media->collection_name] ?? null;

            // A disk given for the collection holds the conversions too (whatever MEDIA_CONVERSIONS_DISK says).
            $media->copy($to, $media->collection_name, $disk ?? (string) $media->disk, fileAdderCallback: $disk === null ? null : fn (FileAdder $adder): FileAdder => $adder->storingConversionsOnDisk($disk));
            $copied++;
        }

        return $copied;
    }

    public function searchImages(?string $term = null, array $filters = [], int $perPage = 24, ?string $sortBy = null, string $sortDirection = 'desc'): LengthAwarePaginator
    {
        $direction = $sortDirection === 'asc' ? 'asc' : 'desc';
        $column = in_array($sortBy, self::SORT_COLUMNS, true) ? $sortBy : 'created_at';

        return $this->filteredImages($term, $filters)
            ->orderBy($column, $column === 'created_at' && $sortBy === null ? 'desc' : $direction)
            ->orderBy('id', $column === 'created_at' && $sortBy === null ? 'desc' : $direction)
            ->paginate($perPage)
            ->withQueryString();
    }

    public function countImages(?string $term = null, array $filters = []): int
    {
        return $this->filteredImages($term, $filters)->count();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Media>
     */
    private function filteredImages(?string $term, array $filters): Builder
    {
        $term = trim((string) $term);
        $collections = array_values(array_filter((array) ($filters[self::FILTER_COLLECTION] ?? []), 'filled'));

        return $this->imagesQuery()
            ->when($term !== '', function (Builder $query) use ($term): void {
                $like = '%'.addcslashes($term, '%_\\').'%';

                $query->where(function (Builder $query) use ($like): void {
                    $query->where('file_name', 'like', $like)->orWhere('name', 'like', $like);

                    // JSON_UNQUOTE yields a binary collation, so compare lower-cased.
                    foreach ([MediaProperties::ALT_TEXT, MediaProperties::CAPTION, MediaProperties::PLACE] as $property) {
                        $query->orWhereRaw('LOWER(JSON_UNQUOTE(JSON_EXTRACT(custom_properties, ?))) LIKE ?', ['$.'.$property, mb_strtolower($like)]);

                        // The same words in the other languages (the Arabic alt text, caption and place).
                        foreach (Locales::prefixed() as $locale) {
                            $query->orWhereRaw('LOWER(JSON_UNQUOTE(JSON_EXTRACT(custom_properties, ?))) LIKE ?', ['$.'.MediaProperties::translationPath($locale, $property), mb_strtolower($like)]);
                        }
                    }
                });
            })
            ->when($collections !== [], fn (Builder $query) => $query->whereIn('collection_name', $collections))
            ->when(filled($filters[self::FILTER_TREATMENT] ?? null), fn (Builder $query) => $query->where('custom_properties->'.MediaProperties::TREATMENT, $filters[self::FILTER_TREATMENT]))
            ->when(filled($filters[self::FILTER_MODEL] ?? null), fn (Builder $query) => $query->where('model_type', $filters[self::FILTER_MODEL]))
            ->when((bool) ($filters[self::FILTER_INCOMPLETE] ?? false), fn (Builder $query) => $this->whereIncomplete($query))
            ->when((bool) ($filters[self::FILTER_MISSING_ALT] ?? false), fn (Builder $query) => $this->whereMissing($query, MediaProperties::ALT_TEXT))
            ->when((bool) ($filters[self::FILTER_UNUSED] ?? false), fn (Builder $query) => $this->whereUnused($query))
            ->when(filled($filters[self::FILTER_ALBUM] ?? null), fn (Builder $query) => $query->where('model_type', (new Album)->getMorphClass())->where('model_id', (int) $filters[self::FILTER_ALBUM]));
    }

    public function countIncompleteImages(): int
    {
        return $this->whereIncomplete($this->imagesQuery())->count();
    }

    public function countMissingAltText(): int
    {
        return $this->whereMissing($this->imagesQuery(), MediaProperties::ALT_TEXT)->count();
    }

    /**
     * @return Builder<Media>
     */
    private function imagesQuery(): Builder
    {
        return LocalizedMedia::query()->whereIn('collection_name', MediaCollections::images());
    }

    /**
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    private function whereMissing(Builder $query, string $property): Builder
    {
        $path = 'custom_properties->'.$property;

        return $query->where(fn (Builder $query) => $query->whereNull($path)->orWhere($path, ''));
    }

    /**
     * Images whose record no longer exists or sits in the trash: nothing on
     * the site shows them.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    private function whereUnused(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            foreach (ContentTypes::all() as $type) {
                /** @var Model $owner */
                $owner = new $type['model'];

                $query->orWhere(fn (Builder $query) => $query
                    ->where('model_type', $owner->getMorphClass())
                    ->whereNotIn('model_id', $owner->newQuery()->select($owner->getKeyName())));
            }
        });
    }

    /**
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    private function whereIncomplete(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            foreach (MediaProperties::details() as $property) {
                $path = 'custom_properties->'.$property;

                $query->orWhereNull($path)->orWhere($path, '');
            }
        });
    }
}
