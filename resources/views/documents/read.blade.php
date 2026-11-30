{{--
    A publication's or a teaching material's PDF, read on the site only (App\Constants\DocumentDelivery::ViewOnly).
    Like the CV, it is view-only: no download, print or file link anywhere on the page, and on paper only a
    short notice prints. The reader (Alpine `documentReader`, resources/js/document-reader.js) fetches the
    pages through a short-lived address bound to this visit; the page itself is never cached.
--}}
@use('App\Constants\DocumentViewer')
<x-layouts.public :title="$title" :description="filled($summary) ? \Illuminate\Support\Str::limit(strip_tags((string) $summary), 160) : $section['summary']" :breadcrumb-title="$title">
    <article class="mx-auto max-w-5xl px-4 py-20 sm:px-6 lg:py-28" aria-labelledby="section-title">
        <x-chapter-opening :number="$chapter" :label="$section['label']" :title="$title" level="1" id="section-title" />

        <x-locale.fallback-note :model="$record" />

        @if (filled($summary))
            <p class="t-body mt-8 max-w-measure text-ink" data-rise @contentLang($record, $summaryColumn)>{{ strip_tags((string) $summary) }}</p>
        @endif

        <p class="mt-6 t-label text-accent-text" data-rise>{{ __('Read on this site') }} · {{ $fileType }} · {{ $fileSize }}</p>

        <section class="document-reader" aria-label="{{ __('The document') }}"
                 x-data="documentReader({{ \Illuminate\Support\Js::from([
                     'url' => $streamUrl,
                     'worker' => asset(DocumentViewer::VENDOR_PATH.'/'.DocumentViewer::WORKER_FILE),
                     'cmaps' => asset(DocumentViewer::VENDOR_PATH.'/cmaps').'/',
                     'fonts' => asset(DocumentViewer::VENDOR_PATH.'/standard_fonts').'/',
                     'wasm' => asset(DocumentViewer::VENDOR_PATH.'/wasm').'/',
                     'maxPixelRatio' => DocumentViewer::MAX_PIXEL_RATIO,
                     'header' => [DocumentViewer::REQUEST_HEADER, DocumentViewer::REQUEST_HEADER_VALUE],
                 ]) }})"
                 x-on:keydown="keydown($event)" data-document-reader>
            <div class="document-reader__toolbar" x-ref="toolbar" x-bind:class="{ 'is-stuck': stuck }" role="toolbar" aria-label="{{ __('Reading controls') }}" x-show="state === 'ready'" x-cloak>
                <div class="document-reader__group">
                    {{-- aria-disabled, not disabled: at the first or last page the button keeps keyboard focus. --}}
                    <button type="button" class="document-reader__button" x-on:click="previous()" x-bind:aria-disabled="(current <= 1).toString()">
                        <x-icon name="chevron-left" class="size-4" /><span class="sr-only">{{ __('Previous page') }}</span>
                    </button>
                    <span class="document-reader__status" x-text="pageLabel"></span>
                    <button type="button" class="document-reader__button" x-on:click="next()" x-bind:aria-disabled="(current >= pageCount).toString()">
                        {{-- The flip is on a wrapper so it adds to the icon's own right-to-left mirroring. --}}
                        <span class="inline-flex -scale-x-100"><x-icon name="chevron-left" class="size-4" /></span><span class="sr-only">{{ __('Next page') }}</span>
                    </button>
                </div>
                <div class="document-reader__group">
                    <button type="button" class="document-reader__button" x-on:click="zoom(-1)" aria-label="{{ __('Zoom out') }}">−</button>
                    <span class="document-reader__status" x-text="zoomLabel"></span>
                    <button type="button" class="document-reader__button" x-on:click="zoom(1)" aria-label="{{ __('Zoom in') }}">+</button>
                </div>
            </div>

            <p class="document-reader__message" x-show="state === 'loading'" role="status">{{ __('Opening the document…') }}</p>
            <div class="document-reader__message" x-show="state === 'expired'" x-cloak role="alert">
                <p>{{ __('This reading link has expired. Open the document again to keep reading.') }}</p>
                <button type="button" class="document-reader__button mt-4" x-on:click="reload()">{{ __('Open it again') }}</button>
            </div>
            <p class="document-reader__message" x-show="state === 'error'" x-cloak role="alert">{{ __('The document could not be opened. Reload the page to try again.') }}</p>

            <div class="document-reader__pages" x-ref="pages" x-show="state === 'ready'" x-cloak>
                <template x-for="number in pageCount" :key="number">
                    <div class="document-reader__page" x-bind:data-page="number" tabindex="-1"></div>
                </template>
            </div>

            <p class="sr-only" aria-live="polite" x-text="announcement"></p>
            <noscript><p class="document-reader__noscript">{{ __('This document is read on the site, which needs JavaScript. Turn it on to read it.') }}</p></noscript>
            <p class="document-reader__print-notice">{{ __(':title can be read on :url.', ['title' => $title, 'url' => url()->current()]) }}</p>
        </section>

        <p class="mt-12"><a href="{{ $backUrl }}" class="link-meta"><x-icon name="arrow-left" class="size-4" /> {{ __('Back to :section', ['section' => $section['title']]) }}</a></p>
    </article>
</x-layouts.public>
