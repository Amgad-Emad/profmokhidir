<?php

declare(strict_types=1);

namespace App\Constants;

/**
 * The on-site document reader (App\Constants\DocumentDelivery::ViewOnly): a PDF
 * drawn page by page from bytes the page fetches through a short-lived signed
 * address bound to the visitor's session. The address is never printed as a
 * link, is refused when opened as a page (the browser's own viewer would offer
 * Download and Print) and its response is never cached.
 */
final class DocumentViewer
{
    /** How long a stream address stays valid; the reader page makes a new one on every visit. */
    public const int STREAM_URL_MINUTES = 10;

    /** The query parameter that binds a stream address to the session that asked for it. */
    public const string SESSION_PARAMETER = 'reader';

    /**
     * The header the reader sends with its fetch (value REQUEST_HEADER_VALUE). A page opened in the
     * browser (a navigation, a frame, an embed) cannot send a custom header, and another site cannot
     * either without a CORS preflight the site never answers: a stream without it is refused.
     */
    public const string REQUEST_HEADER = 'X-Document-Reader';

    public const string REQUEST_HEADER_VALUE = '1';

    /** Where scripts/copy-pdfjs.mjs puts the PDF.js worker, character maps and standard fonts (served as is). */
    public const string VENDOR_PATH = 'vendor/pdfjs';

    public const string WORKER_FILE = 'pdf.worker.min.mjs';

    /** Canvas resolution cap (device pixels per CSS pixel), so phones do not run out of memory. */
    public const int MAX_PIXEL_RATIO = 2;

    /**
     * Fetch destinations a stream refuses: opened as a page, a frame or an
     * embed, a PDF would show in the browser's viewer with its download button.
     * The reader fetches with fetch(), whose destination is "empty".
     *
     * @var list<string>
     */
    public const array FORBIDDEN_DESTINATIONS = ['document', 'iframe', 'frame', 'embed', 'object'];

    /** Route names: the reader pages (per language) and the byte streams (one for both languages). */
    public const string PUBLICATION_READ_ROUTE = 'publications.read';

    public const string PUBLICATION_STREAM_ROUTE = 'publications.stream';

    public const string PUBLICATION_DOWNLOAD_ROUTE = 'publications.download';

    public const string TEACHING_READ_ROUTE = 'teaching.read';

    public const string TEACHING_STREAM_ROUTE = 'teaching.stream';

    /** Paths under each section (publications/{slug}/read, teaching/{material}/read, .../stream). */
    public const string READ_SEGMENT = 'read';

    public const string STREAM_SEGMENT = 'stream';

    public const string DOWNLOAD_SEGMENT = 'file';

    /**
     * The headers every stream is sent with (they replace the media library's own caching headers).
     *
     * @return array<string, string>
     */
    public static function streamHeaders(): array
    {
        return [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Content-Security-Policy' => "sandbox; default-src 'none'; frame-ancestors 'none'",
            'Referrer-Policy' => 'no-referrer',
        ];
    }
}
