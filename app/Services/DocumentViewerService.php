<?php

declare(strict_types=1);

namespace App\Services;

use App\Constants\DocumentViewer;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The on-site document reader's byte stream (App\Constants\DocumentViewer).
 * Each reader page gets a stream address that is signed, valid for a few
 * minutes and bound to the visitor's session, so a copied address does not
 * work elsewhere or later. A stream opened as a page (where the browser's PDF
 * viewer would offer Download and Print) is refused, and the bytes are sent
 * inline and never cached. This deters downloading; it cannot stop someone
 * determined from keeping what their browser shows.
 */
class DocumentViewerService
{
    public function __construct(private readonly MediaService $media) {}

    /**
     * A signed stream address for the current session.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function streamUrl(string $route, array $parameters, Session $session): string
    {
        return URL::temporarySignedRoute(
            $route,
            now()->addMinutes(DocumentViewer::STREAM_URL_MINUTES),
            [...$parameters, DocumentViewer::SESSION_PARAMETER => $this->binding($session)],
        );
    }

    /**
     * Why a stream request is refused, or null when it may be served. (The signature and its
     * expiry are checked by the route's "signed" middleware first.)
     */
    public function refusal(Request $request): ?string
    {
        $binding = (string) $request->query(DocumentViewer::SESSION_PARAMETER, '');

        if (! $request->hasSession() || ! hash_equals($this->binding($request->session()), $binding)) {
            return 'session';
        }

        // Only the reader's own fetch: it sends this header, which a page opened in the browser cannot.
        if ($request->headers->get(DocumentViewer::REQUEST_HEADER) !== DocumentViewer::REQUEST_HEADER_VALUE) {
            return 'reader';
        }

        $destination = strtolower((string) $request->headers->get('Sec-Fetch-Dest', ''));

        // Where the browser says what the request is for, it must be a script's fetch ("empty").
        if ($destination !== '' && ($destination !== 'empty' || in_array($destination, DocumentViewer::FORBIDDEN_DESTINATIONS, true))) {
            return 'destination';
        }

        return null;
    }

    /**
     * The file's bytes for the reader: inline, never cached, never indexed.
     */
    public function stream(Media $file): StreamedResponse
    {
        return $this->media->inlineResponse($file, DocumentViewer::streamHeaders());
    }

    private function binding(Session $session): string
    {
        return substr(hash_hmac('sha256', 'document-reader|'.$session->getId(), (string) config('app.key')), 0, 40);
    }
}
