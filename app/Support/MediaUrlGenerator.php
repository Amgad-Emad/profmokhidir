<?php

declare(strict_types=1);

namespace App\Support;

use App\Constants\Disks;
use App\Constants\WithheldMedia;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\Support\UrlGenerator\DefaultUrlGenerator;

/**
 * The media library's addresses. A file on the public disk keeps its plain /storage address;
 * a file on the withheld disk (a draft's or a trashed record's picture or video) gets a
 * short-lived signed address of WithheldMediaController instead, relative to the site, naming
 * the media id and the file's path inside that media item's directory.
 */
class MediaUrlGenerator extends DefaultUrlGenerator
{
    public function getUrl(): string
    {
        return $this->isWithheld() ? $this->signedUrl(self::expiry()) : parent::getUrl();
    }

    public function getTemporaryUrl(DateTimeInterface $expiration, array $options = []): string
    {
        return $this->isWithheld() ? $this->signedUrl($expiration) : parent::getTemporaryUrl($expiration, $options);
    }

    /**
     * When a signed address made now stops working: at least WithheldMedia::URL_TTL_MINUTES
     * from now, rounded up to the next step, so addresses made within one step are identical.
     */
    public static function expiry(): CarbonImmutable
    {
        $step = WithheldMedia::URL_STEP_MINUTES * 60;
        $now = CarbonImmutable::now()->getTimestamp();

        return CarbonImmutable::createFromTimestamp((int) (ceil($now / $step) * $step) + WithheldMedia::URL_TTL_MINUTES * 60);
    }

    private function isWithheld(): bool
    {
        return $this->getDiskName() === Disks::WITHHELD;
    }

    private function signedUrl(DateTimeInterface $expiration): string
    {
        // The file's path inside the media item's own directory: its name, or conversions/<name>.
        $path = Str::after($this->getPathRelativeToRoot(), $this->pathGenerator->getPath($this->media));

        // The version changes with the file (a replaced image), so a redrawn screen loads the new one.
        return URL::temporarySignedRoute(WithheldMedia::ROUTE, $expiration, [
            'media' => $this->media->getKey(),
            'path' => $path,
            'v' => $this->media->updated_at?->getTimestamp(),
        ], absolute: false);
    }
}
