<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Constants\CommunityStatus;
use RuntimeException;

class CommunityApplicationException extends RuntimeException
{
    public static function invalidTransition(CommunityStatus $from, CommunityStatus $to): self
    {
        // The statuses as people read them, in the admin's language (not the stored codes).
        return new self(__('A :from application cannot become :to.', ['from' => mb_strtolower($from->label()), 'to' => mb_strtolower($to->label())]));
    }
}
