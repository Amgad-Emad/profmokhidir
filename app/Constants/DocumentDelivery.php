<?php

declare(strict_types=1);

namespace App\Constants;

use App\Constants\Concerns\HasValues;

/**
 * How visitors get a publication's or a teaching material's file: read on this
 * site only (a PDF drawn page by page in the document reader, never offered as
 * a file), or downloaded. A file read on the site is a deterrent, not a lock:
 * what a browser shows can still be captured.
 */
enum DocumentDelivery: string
{
    use HasValues;

    case ViewOnly = 'view-only';
    case Download = 'download';

    /** Where a new record starts (the owner's choice); stored records default to Download in the database. */
    public const self DEFAULT_FOR_NEW = self::ViewOnly;

    public function label(): string
    {
        return match ($this) {
            self::ViewOnly => __('Read on this site'),
            self::Download => __('Download'),
        };
    }

    public function hint(): string
    {
        return match ($this) {
            self::ViewOnly => __('Visitors read the PDF page by page on the site; it is never offered as a file. Only PDF files can be read this way.'),
            self::Download => __('Visitors download the file.'),
        };
    }

    public function allowsDownload(): bool
    {
        return $this === self::Download;
    }

}
