<?php

declare(strict_types=1);

namespace App\Constants;

/**
 * Sizing and tones of the brand mark (<x-brand.mark>); the artwork itself is
 * BrandAssets::MARK, with BrandAssets::ICON standing in below DISC_BELOW_PX.
 */
final class BrandMark
{
    public const string TITLE = 'Professor Mohamed Osman Khidir';

    /** Below this rendered size the ring is replaced by a solid evergreen disc with ivory letters. */
    public const int DISC_BELOW_PX = 32;

    /** Clear space on every side, as a fraction of the ring diameter. */
    public const float CLEAR_SPACE_RATIO = 1 / 6;

    /** Default rendered size (ring diameter) in CSS pixels. */
    public const int DEFAULT_SIZE_PX = 48;

    /** Letters on a dark surface. */
    public const string TONE_IVORY = 'ivory';

    /** Letters on a light surface. */
    public const string TONE_EVERGREEN = 'evergreen';

    public const string DEFAULT_TONE = self::TONE_IVORY;

    /**
     * @return list<string>
     */
    public static function tones(): array
    {
        return [self::TONE_IVORY, self::TONE_EVERGREEN];
    }

    public static function isDisc(int $size): bool
    {
        return $size < self::DISC_BELOW_PX;
    }

    /** Clear space in CSS pixels for a given ring diameter. */
    public static function clearSpace(int $size): float
    {
        return round($size * self::CLEAR_SPACE_RATIO, 2);
    }

    /** Hex colour of the letters for a tone (the disc variant is always ivory on evergreen). */
    public static function inkFor(string $tone, int $size): string
    {
        if (self::isDisc($size)) {
            return Brand::IVORY;
        }

        return $tone === self::TONE_EVERGREEN ? Brand::EVERGREEN : Brand::IVORY;
    }
}
