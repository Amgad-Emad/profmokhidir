@inject('terms', 'App\Services\TermTranslationService')
@inject('pageCopy', 'App\Services\PageContentService')
<x-layouts.public :title="$item->title" :description="$item->summary">
    <article class="mx-auto max-w-7xl px-4 py-20 sm:px-6 lg:py-28" aria-labelledby="section-title">
        <div class="mx-auto max-w-measure">
            <x-chapter-opening :number="$chapter" :label="$section['label']" :title="$item->title" level="1" id="section-title" />

            <x-locale.fallback-note :model="$item" />

            <x-meta class="mt-8" :items="[$terms->label(\App\Constants\TermVocabulary::OtherType, $item->item_type), $terms->label(\App\Constants\TermVocabulary::OtherCategory, $item->category), $item->date]" data-rise />

            @if (filled($item->summary))
                <p class="mt-10 font-display text-2xl font-light italic leading-snug text-ink-muted" data-rise @contentLang($item, 'summary')>{{ $item->summary }}</p>
            @endif

            @if ($body !== '')
                @php $bodyLang = \App\Constants\Locales::attributesFor($item, 'body'); @endphp
                <div class="prose-bio mt-10" data-rise{!! $bodyLang->isEmpty() ? '' : ' '.$bodyLang !!}>{!! $body !!}</div>
            @endif

            @if ($images->isNotEmpty())
                {{-- The item's own images (a notice, a document), each with its caption; they open in the lightbox. --}}
                <div class="mt-12 grid gap-10" x-data="lightbox" data-other-images>
                    @foreach ($images as $image)
                        <x-photo :media="$image" :lightbox="true" :show-caption="true" sizes="(min-width: 768px) 42rem, calc(100vw - 2rem)" />
                    @endforeach
                    <x-lightbox :label="$item->title" />
                </div>
            @endif

            <nav class="mt-16" aria-label="{{ __('Back') }}" data-rise>
                <hr class="rule-brass" data-rule>
                <x-button :href="$section['url']" class="mt-10">{{ $pageCopy->text('other', 'back_label') }}</x-button>
            </nav>
        </div>
    </article>
</x-layouts.public>
