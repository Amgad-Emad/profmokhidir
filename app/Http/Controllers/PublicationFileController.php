<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Publication;
use App\Services\PublicationService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Download a publication's full-text file, when it is offered as a download
 * (not read on the site only). The file sits on the private disk, so this
 * checked route is the only way to it.
 */
class PublicationFileController extends Controller
{
    use AuthorizesRequests;

    public function download(Request $request, int $publication, PublicationService $publications): Response
    {
        $record = $publications->find($publication);
        abort_if(! $record instanceof Publication, 404);
        $this->authorize('download', $record);

        $file = $record->file();
        abort_if($file === null, 404);

        $response = $file->toResponse($request);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
