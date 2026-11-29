<?php

declare(strict_types=1);

namespace App\Constants;

use App\Constants\Concerns\HasValues;

/**
 * The kind of photo an image is (a portrait or an archive print). It only sets a class on the
 * frame (App\Support\ResponsiveImage) and lets the sign-in screen pick an archive print
 * (App\Services\AuthPageService): every photo shows in its original colours.
 */
enum MediaTreatment: string
{
    use HasValues;

    case Portrait = 'portrait';
    case Archive = 'archive';

    public function label(): string
    {
        return match ($this) {
            self::Portrait => __('Portrait photo'),
            self::Archive => __('Archive photo'),
        };
    }
}
