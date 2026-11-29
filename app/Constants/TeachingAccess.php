<?php

declare(strict_types=1);

namespace App\Constants;

use App\Constants\Concerns\HasValues;

/**
 * Who may open a teaching material's file. Every teaching file lives on the
 * private disk (no /storage address); members-only ones are opened through a
 * link that expires.
 */
enum TeachingAccess: string
{
    use HasValues;

    case Public = 'public';
    case Members = 'members';

    /** How long a signed link to a members-only file stays valid. */
    public const int SIGNED_URL_MINUTES = 60;

    /** The line under a members-only material on the syllabus. */
    public const string MEMBERS_NOTE = 'For members of the Scientific Community';

    public function label(): string
    {
        return match ($this) {
            self::Public => __('Public'),
            self::Members => __('Community members'),
        };
    }

    public function disk(): string
    {
        return Disks::PRIVATE;
    }
}
