<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Constants\Disks;
use App\Constants\WithheldMedia;
use App\Services\MediaService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves a file of a record that is not on the site (a draft's or a trashed record's picture
 * or video) from the withheld disk. The address is signed and short-lived (the "signed"
 * middleware; App\Support\MediaUrlGenerator makes it), names the media id and the file's
 * path inside that item's own directory, and only files on the withheld disk are served.
 * Range requests are answered, so a video can be played and sought.
 */
class WithheldMediaController extends Controller
{
    public function __invoke(int $media, string $path, MediaService $files): BinaryFileResponse
    {
        $item = $files->find($media);
        $file = $item === null ? null : $files->resolveFile($item, $path);

        abort_if($file === null || $file['disk'] !== Disks::WITHHELD, 404);

        $headers = WithheldMedia::headers();

        // The original has its recorded type; a conversion's type is read from the file.
        if ($path === $item->file_name && filled($item->mime_type)) {
            $headers['Content-Type'] = (string) $item->mime_type;
        }

        // Not public: the file may be kept by no shared cache. Ranges are answered by prepare().
        return new BinaryFileResponse($file['path'], 200, $headers, public: false);
    }
}
