{{--
    One tribute as a page of the book of remembrance: the words in Cormorant italic with
    generous leading, the name in small caps, relationship and place as a label and,
    for approved tributes with a card, a quiet link to save the share card. `heading`
    is the heading level of the (visually hidden) author heading; `cardUrl` is optional.
--}}
@props(['tribute', 'cardUrl' => null, 'cardLabel' => null, 'heading' => 3])
@php
    $level = in_array((int) $heading, [2, 3, 4], true) ? (int) $heading : 3;
    $tag = 'h'.$level;
    $cardLabel ??= __(\App\Constants\PageDefinitions\TributeBlocks::SHARE_LABEL);
    $paragraphs = preg_split('/\R{2,}/u', trim((string) $tribute->message)) ?: [];
@endphp
<article {{ $attributes->class(['tribute-entry']) }}>
    <blockquote class="tribute-entry__text" dir="auto">
        @foreach ($paragraphs as $index => $paragraph)
            <p>@if ($index === 0)<span class="hang-quote">&ldquo;</span>@endif@typeset($paragraph)@if ($loop->last)&rdquo;@endif</p>
        @endforeach
    </blockquote>
    <footer class="tribute-entry__footer">
        <div class="tribute-entry__byline">
            <{{ $tag }} class="tribute-entry__author smallcaps" dir="auto">@typeset($tribute->name)</{{ $tag }}>
            <x-meta class="tribute-entry__meta" :items="[$tribute->relationship?->label(), $tribute->location]" />
        </div>
        @if ($cardUrl)
            <a href="{{ $cardUrl }}" class="tribute-entry__card t-label" download="{{ \App\Constants\TributeCards::filename((int) $tribute->getKey()) }}">{{ $cardLabel }}<span class="sr-only"> {{ __('for the tribute from :name (PNG image)', ['name' => $tribute->name]) }}</span><x-icon name="download" class="size-4" /></a>
        @endif
    </footer>
</article>
