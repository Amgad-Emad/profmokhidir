<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Services\MediaVisibilityService;
use Spatie\MediaLibrary\Conversions\Events\ConversionHasBeenCompletedEvent;
use Spatie\MediaLibrary\ResponsiveImages\Events\ResponsiveImagesGeneratedEvent;

/**
 * A queued conversion keeps the media row it loaded when it started, so when the record was
 * published, unpublished or trashed meanwhile (its files moved to the other disk), the job still
 * writes its thumbnails to the old disk. They are moved to the disk the row now names
 * (MediaVisibilityService::conversionsWritten()). A failure is reported and left for
 * media:withhold-unpublished, so the upload or job itself does not fail.
 */
class MoveStrayConversions
{
    public function __construct(private readonly MediaVisibilityService $visibility) {}

    public function handle(ConversionHasBeenCompletedEvent $event): void
    {
        rescue(fn () => $this->visibility->conversionsWritten($event->media));
    }

    public function handleResponsiveImages(ResponsiveImagesGeneratedEvent $event): void
    {
        rescue(fn () => $this->visibility->conversionsWritten($event->media));
    }
}
