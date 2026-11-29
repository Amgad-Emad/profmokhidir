<?php

declare(strict_types=1);

namespace App\Services;

use App\Constants\Disks;
use App\Constants\DocumentDelivery;
use App\Constants\MediaCollections;
use App\Constants\Uploads;
use App\Models\Publication;
use App\Models\TeachingMaterial;

/**
 * Brings stored documents in line with how they are served now: every
 * publication and teaching file on the private disk (no /storage address
 * reaches it), and, when asked, every PDF switched to "read on this site".
 * Safe to run again: what is already right is left alone.
 */
class DocumentDeliveryService
{
    public function __construct(
        private readonly MediaService $media,
        private readonly PublicationService $publications,
        private readonly TeachingMaterialService $materials,
    ) {}

    /**
     * @return array{moved: int, switched: int, kept: int, orphans: int}
     */
    public function reconcile(bool $makePdfsViewOnly = false, bool $dryRun = false): array
    {
        $moved = 0;
        $orphans = 0;

        foreach ($this->media->filesNotOnDisk(MediaCollections::FILE, Disks::PRIVATE) as $file) {
            $owner = $file->model;

            if (! $owner instanceof Publication && ! $owner instanceof TeachingMaterial) {
                // A file whose record is gone entirely: reported, so it can be removed by hand.
                $orphans++;

                continue;
            }

            if (! $dryRun) {
                $this->media->moveToDisk($file, $owner, MediaCollections::FILE, Disks::PRIVATE);
            }

            $moved++;
        }

        $switched = 0;
        $kept = 0;

        if ($makePdfsViewOnly) {
            foreach ([$this->publications, $this->materials] as $service) {
                foreach ($service->allWhereWithTrashed('delivery', DocumentDelivery::Download) as $record) {
                    $file = $this->media->first($record, MediaCollections::FILE);

                    if ($file === null) {
                        continue;
                    }

                    if (! in_array(strtolower(pathinfo((string) $file->file_name, PATHINFO_EXTENSION)), Uploads::VIEW_ONLY_EXTENSIONS, true)) {
                        // Word, PowerPoint and ZIP files cannot be read on the site: they stay downloadable.
                        $kept++;

                        continue;
                    }

                    if (! $dryRun) {
                        $service->update($record, ['delivery' => DocumentDelivery::ViewOnly]);
                    }

                    $switched++;
                }
            }
        }

        if (! $dryRun) {
            $this->publications->flushCache();
            $this->materials->flushCache();
        }

        return ['moved' => $moved, 'switched' => $switched, 'kept' => $kept, 'orphans' => $orphans];
    }
}
