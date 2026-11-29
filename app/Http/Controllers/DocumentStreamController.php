<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Constants\Uploads;
use App\Models\Publication;
use App\Models\TeachingMaterial;
use App\Services\DocumentViewerService;
use App\Services\PublicationService;
use App\Services\TeachingMaterialService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\Response;

/**
 * The bytes behind the on-site document reader. The address is signed and
 * short-lived (the "signed" middleware), bound to the session that opened the
 * reader, refused when opened as a page, and the file is checked again on every
 * request: only files read on the site only are streamed here.
 */
class DocumentStreamController extends Controller
{
    use AuthorizesRequests;

    public function publication(Request $request, int $publication, PublicationService $publications, DocumentViewerService $viewer): Response
    {
        $record = $publications->find($publication);
        abort_if(! $record instanceof Publication || ! $record->isViewOnly(), 404);
        $this->authorize('read', $record);

        return $this->serve($request, $record->file(), $viewer);
    }

    public function teaching(Request $request, int $material, TeachingMaterialService $materials, DocumentViewerService $viewer): Response
    {
        $record = $materials->find($material);
        abort_if(! $record instanceof TeachingMaterial || ! $record->isViewOnly(), 404);
        $this->authorize('read', $record);

        return $this->serve($request, $record->file(), $viewer);
    }

    private function serve(Request $request, ?Media $file, DocumentViewerService $viewer): Response
    {
        abort_if($file === null || ! in_array(strtolower(pathinfo((string) $file->file_name, PATHINFO_EXTENSION)), Uploads::VIEW_ONLY_EXTENSIONS, true), 404);
        abort_if($viewer->refusal($request) !== null, 403, __('This document can only be read on its page on the site.'));

        return $viewer->stream($file);
    }
}
