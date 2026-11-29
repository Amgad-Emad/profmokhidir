<?php

declare(strict_types=1);

namespace App\Services;

use App\Constants\CacheKeys;
use App\Constants\Disks;
use App\Constants\WithheldMedia;
use App\Repositories\Contracts\MediaRepositoryInterface;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Keeps the pictures and video files of a record on the disk its status calls for: the public
 * disk while it is published and not in the trash, the withheld disk otherwise (a draft, or in
 * the trash), so no /storage address reaches what visitors may not see. Files move in place
 * (MediaRepositoryInterface::relocate()), keeping their ids. Only the collections listed in
 * WithheldMedia::collections() are concerned; files on any other disk (the private one) are
 * never touched.
 */
class MediaVisibilityService
{
    /** The disks this service moves files between. */
    private const array MANAGED_DISKS = [Disks::PUBLIC, Disks::WITHHELD];

    public function __construct(
        private readonly MediaRepositoryInterface $media,
        private readonly CacheRepository $cache,
    ) {}

    /**
     * Whether a model's files in this collection follow its status.
     */
    public function manages(Model $owner, string $collection): bool
    {
        return in_array($collection, WithheldMedia::collectionsOf($owner::class), true);
    }

    /**
     * Whether the record is kept off the site: a draft, or in the trash.
     */
    public function hidden(Model $owner): bool
    {
        $trashed = method_exists($owner, 'trashed') && $owner->trashed();
        $published = method_exists($owner, 'isPublished') && $owner->isPublished();

        return $trashed || ! $published;
    }

    /**
     * The disk a new file of this collection goes to (MediaService::attach()): the withheld
     * one while the record is hidden, else null (the collection's own disk).
     */
    public function diskFor(Model $owner, string $collection): ?string
    {
        return $this->manages($owner, $collection) && $this->hidden($owner) ? Disks::WITHHELD : null;
    }

    /**
     * diskFor() for every collection of the record that has one now, so a copy of another
     * record's files (a duplicate) goes straight to it.
     *
     * @return array<string, string> collection => disk
     */
    public function disksFor(Model $owner): array
    {
        $disks = [];

        foreach (WithheldMedia::collectionsOf($owner::class) as $collection) {
            $disk = $this->diskFor($owner, $collection);

            if ($disk !== null) {
                $disks[$collection] = $disk;
            }
        }

        return $disks;
    }

    /**
     * The disk a file belongs on now, or null when this service leaves it where it is.
     */
    public function targetDisk(Media $media, ?Model $owner): ?string
    {
        if (! in_array((string) $media->disk, self::MANAGED_DISKS, true)) {
            return null;
        }

        if ($owner === null) {
            // The record is gone: nothing on the site shows the file.
            return in_array((string) $media->collection_name, WithheldMedia::collectionsOf((string) $media->model_type), true) ? Disks::WITHHELD : null;
        }

        if (! $this->manages($owner, (string) $media->collection_name)) {
            return null;
        }

        return $this->hidden($owner) ? Disks::WITHHELD : Disks::PUBLIC;
    }

    /**
     * Move a record's files to the disk its status calls for. Returns how many moved. A move
     * that fails (a full disk, another move holding the item's lock too long) is reported and
     * left where it is, for the next save or media:withhold-unpublished to retry: the status
     * change that called this has already been saved and audited.
     */
    public function sync(Model $owner): int
    {
        $collections = WithheldMedia::collectionsOf($owner::class);

        if ($collections === [] || ! $owner instanceof HasMedia || ! $owner->exists) {
            return 0;
        }

        $moved = 0;

        foreach ($this->media->ownedIn($owner, $collections) as $media) {
            try {
                $moved += $this->place($media, $this->targetDisk($media, $owner)) ? 1 : 0;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        if ($moved > 0) {
            $this->flushPublicCaches();

            // A record's loaded media still name the old disk.
            $owner->unsetRelation('media');
        }

        return $moved;
    }

    /**
     * Put every concerned file on the disk its record's status calls for (the original and
     * its conversions alike), delete the copies an interrupted move left on the other disk,
     * once any conversion found only there is brought over, and make again the conversions
     * missing everywhere (media:withhold-unpublished). Running it again changes nothing.
     *
     * @return array{withheld: int, published: int, leftovers: int, regenerated: int}
     */
    public function reconcile(bool $dryRun = false): array
    {
        $result = ['withheld' => 0, 'published' => 0, 'leftovers' => 0, 'regenerated' => 0, 'failed' => 0];

        foreach ($this->media->inCollectionsWithOwners(WithheldMedia::collections()) as $media) {
            // One item that cannot be moved (a missing or unreadable file) is reported and left for
            // the next run; it never stops the others.
            try {
                $this->reconcileOne($media, $dryRun, $result);
            } catch (\Throwable $exception) {
                report($exception);
                $result['failed']++;
            }
        }

        if (! $dryRun && array_sum($result) > 0) {
            $this->flushPublicCaches();
        }

        return $result;
    }

    /**
     * A queued conversion or responsive image of this item was just written, to the disk the
     * job's copy of the row named (MoveStrayConversions). When the row has moved since the job
     * started, the files go where it now points; a conversion the move lost on the way is made again.
     */
    public function conversionsWritten(Media $media): void
    {
        $writtenTo = $this->conversionsDisk($media);

        if (! $media->exists || ! in_array($writtenTo, self::MANAGED_DISKS, true)) {
            return;
        }

        $current = $this->media->find((int) $media->getKey());

        if ($current === null || $this->conversionsDisk($current) === $writtenTo) {
            return;
        }

        $this->media->moveStrayConversions($current, $writtenTo);
        $this->media->regenerateConversions($current, $this->media->missingConversions($current));
    }

    private function place(Media $media, ?string $disk): bool
    {
        if ($disk === null || ($media->disk === $disk && $this->conversionsDisk($media) === $disk)) {
            return false;
        }

        $this->media->relocate($media, $disk);

        return true;
    }

    private function conversionsDisk(Media $media): string
    {
        return (string) ($media->conversions_disk ?: $media->disk);
    }

    /**
     * Cached pages hold media items with their old disk (an editable page's images, the sign-in
     * portrait, the sections' listings), so they are read again.
     */
    private function flushPublicCaches(): void
    {
        foreach (CacheKeys::all() as $key) {
            if ($key !== CacheKeys::SETTINGS) {
                $this->cache->forget($key);
            }
        }

        app(PageContentService::class)->flush();
    }

    /**
     * Bring one media item in line with its owner (see reconcile()), counting into $result.
     *
     * @param  array<string, int>  $result
     */
    private function reconcileOne(Media $media, bool $dryRun, array &$result): void
    {
        /** @var Model|null $owner */
        $owner = $media->getRelation('model');
        $target = $this->targetDisk($media, $owner);

        if ($target !== null && ($target !== $media->disk || $target !== $this->conversionsDisk($media))) {
            $result[$target === Disks::WITHHELD ? 'withheld' : 'published']++;

            if (! $dryRun) {
                $this->place($media, $target);
            }
        }

        if (! in_array((string) $media->disk, self::MANAGED_DISKS, true)) {
            return;
        }

        // A disk that does not hold the file keeps no copy of it (removeLeftovers() skips the one that does).
        foreach (self::MANAGED_DISKS as $other) {
            if (! ($dryRun && $other === $target) && $this->media->removeLeftovers($media, $other, $dryRun)) {
                $result['leftovers']++;
            }
        }

        // A conversion a queued job wrote to a disk the row no longer names, and that no copy kept.
        $missing = $this->media->missingConversions($media);

        if ($missing !== []) {
            $result['regenerated']++;

            if (! $dryRun) {
                $this->media->regenerateConversions($media, $missing);
            }
        }
    }
}
