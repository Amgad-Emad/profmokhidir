<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Constants\DocumentViewer;
use App\Constants\Sections;
use App\Constants\Uploads;
use App\Models\Publication;
use App\Models\TeachingMaterial;
use App\Services\DocumentViewerService;
use App\Services\NavigationService;
use App\Services\PublicationService;
use App\Services\TeachingMaterialService;
use App\View\Components\FileLink;
use App\Support\FileSize;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * The on-site reader of a publication's or a teaching material's PDF that is
 * read on the site only: a public page (no Livewire) whose reader fetches the
 * pages through a short-lived stream address. Like the CV, there is no
 * download, print or file link on it; the page itself is never cached because
 * it holds that address.
 */
class DocumentReaderController extends Controller
{
    use AuthorizesRequests;

    public function publication(Request $request, string $publication, PublicationService $publications, DocumentViewerService $viewer, NavigationService $navigation): Response
    {
        $record = $publications->findPublishedBySlug($publication)
            ?? ($request->user()?->canAccessAdmin() ? $publications->findBySlug($publication) : null);

        abort_if(! $record instanceof Publication || ! $record->isViewOnly(), 404);
        $this->authorize('read', $record);
        $file = $record->file();
        abort_if($file === null, 404);

        return $this->page($request, $file, $viewer->streamUrl(DocumentViewer::PUBLICATION_STREAM_ROUTE, ['publication' => $record->getKey()], $request->session()), [
            'record' => $record,
            'title' => (string) $record->title,
            'summary' => $record->abstract,
            'summaryColumn' => 'abstract',
            'section' => $navigation->section(Sections::PUBLICATIONS, Sections::PUBLICATIONS),
            'chapter' => $navigation->chapter(Sections::PUBLICATIONS),
            'backUrl' => route(Sections::definitions()[Sections::PUBLICATIONS]['route']).'#publication-'.$record->slug,
        ]);
    }

    public function teaching(Request $request, int $material, TeachingMaterialService $materials, DocumentViewerService $viewer, NavigationService $navigation): Response
    {
        $record = $materials->find($material);

        abort_if(! $record instanceof TeachingMaterial || ! $record->isViewOnly(), 404);
        $this->authorize('read', $record);
        $file = $record->file();
        abort_if($file === null, 404);

        return $this->page($request, $file, $viewer->streamUrl(DocumentViewer::TEACHING_STREAM_ROUTE, ['material' => $record->getKey()], $request->session()), [
            'record' => $record,
            'title' => (string) $record->title,
            'summary' => $record->description,
            'summaryColumn' => 'description',
            'section' => $navigation->section(Sections::TEACHING, Sections::TEACHING),
            'chapter' => $navigation->chapter(Sections::TEACHING),
            'backUrl' => route(Sections::definitions()[Sections::TEACHING]['route']),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function page(Request $request, Media $file, string $streamUrl, array $data): Response
    {
        // Only a PDF can be drawn by the reader.
        abort_unless(in_array(strtolower(pathinfo((string) $file->file_name, PATHINFO_EXTENSION)), Uploads::VIEW_ONLY_EXTENSIONS, true), 404);

        $response = response()->view('documents.read', [
            ...$data,
            'streamUrl' => $streamUrl,
            'fileType' => FileLink::typeOf($file),
            'fileSize' => FileSize::format((int) $file->size),
        ]);

        // The page carries a stream address for this session: never kept by a cache or the back button.
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }
}
