<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Publication;
use App\Models\User;
use App\Services\PublicationService;

/**
 * Editing follows ContentPolicy ("manage content"). The full-text file is
 * read on the site by anyone while the publication is published (staff also
 * for drafts), and downloaded only when it is not read on the site only.
 */
class PublicationPolicy extends ContentPolicy
{
    /** The model this policy guards. */
    public const string MODEL = Publication::class;

    public function __construct(private readonly PublicationService $publications) {}

    public function read(?User $user, Publication $publication): bool
    {
        return $this->publications->canRead($publication, $user);
    }

    public function download(?User $user, Publication $publication): bool
    {
        return $this->publications->canDownload($publication, $user);
    }
}
