<?php

declare(strict_types=1);

namespace App\Constants;

use App\Models\Album;
use App\Models\Award;
use App\Models\OtherItem;
use App\Models\Profile;
use App\Models\Video;

/**
 * The pictures and video files of a record that is not on the site (a draft, or in the trash)
 * are kept on the withheld disk (Disks::WITHHELD), out of reach of any /storage address, and
 * shown to the admin screens and signed previews through short-lived signed links
 * (App\Support\MediaUrlGenerator, App\Http\Controllers\WithheldMediaController). Publishing or
 * restoring the record moves them back to the public disk, keeping each media id
 * (App\Services\MediaVisibilityService).
 */
final class WithheldMedia
{
    /** Route name of the signed file address. */
    public const string ROUTE = 'media.withheld';

    /** Address prefix: /media/withheld/{media}/{path}. */
    public const string PATH = '/media/withheld';

    /** How long a signed address works, at least. */
    public const int URL_TTL_MINUTES = 60;

    /**
     * Expiry times are rounded up to this step, so an address stays the same for a while and a
     * Livewire screen that redraws does not reload every picture.
     */
    public const int URL_STEP_MINUTES = 10;

    /**
     * Cache lock key prefix (followed by the media id) held while a media item's files move
     * between disks, so two moves (or a move and a queued conversion) never interleave.
     */
    public const string LOCK_PREFIX = 'media-relocate:';

    /** How long a move may hold the lock before it is released anyway. */
    public const int LOCK_SECONDS = 300;

    /** How long a move waits for another one on the same item before giving up. */
    public const int LOCK_WAIT_SECONDS = 30;

    /** The folders inside a media item's directory a file may be served from (besides the original). */
    public const array SUBDIRECTORIES = ['conversions', 'responsive-images'];

    /**
     * The collections, per content model, whose files go public only while the record is
     * published and not in the trash. Page images (PageBlock), documents (already on the
     * private disk) and chat attachments are not listed.
     *
     * @return array<class-string, list<string>>
     */
    public static function collections(): array
    {
        return [
            Album::class => [MediaCollections::PHOTOS],
            Award::class => [MediaCollections::AWARD_IMAGES],
            OtherItem::class => [MediaCollections::MEDIA],
            Video::class => [MediaCollections::VIDEO, MediaCollections::THUMBNAIL],
            Profile::class => [MediaCollections::PORTRAIT],
        ];
    }

    /**
     * The withheld collections of a model class (empty when its files are never withheld).
     *
     * @return list<string>
     */
    public static function collectionsOf(string $class): array
    {
        return self::collections()[$class] ?? [];
    }

    /**
     * The headers a withheld file is sent with.
     *
     * @return array<string, string>
     */
    public static function headers(): array
    {
        return [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
            'Content-Disposition' => 'inline',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            // Opened on its own, the file can run nothing.
            'Content-Security-Policy' => "sandbox; default-src 'none'",
        ];
    }
}
