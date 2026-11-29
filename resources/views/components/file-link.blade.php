{{-- A file: says what it is ("Download · PDF · 2.1 MB"); a download opens in a new tab, a document's reader page in this one. --}}
@if ($newTab)
<a href="{{ $href }}" target="_blank" rel="noopener" {{ $attributes->class(['link-meta']) }}>{{ $text() }}<span class="sr-only"> {{ __('(opens in a new tab)') }}</span></a>
@else
<a href="{{ $href }}" {{ $attributes->class(['link-meta']) }} data-document-read>{{ $text() }}</a>
@endif
