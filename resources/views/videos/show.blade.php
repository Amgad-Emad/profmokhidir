@inject('pageCopy', 'App\Services\PageContentService')
<x-layouts.public :title="$video->title" :description="$description ?? $section['summary']">
    <article class="mx-auto max-w-7xl px-4 py-20 sm:px-6 lg:py-28">
        <div class="max-w-4xl">
            <x-chapter-opening :number="$chapter" :label="$section['label']" :title="$video->title" level="1" id="section-title" />

            <x-locale.fallback-note :model="$video" />

            <x-video-label :video="$video" class="mt-6" data-rise />

            <div class="mt-10" data-rise>
                <x-video-player :player="$player" :title="$video->title" />
            </div>

            @if (filled($video->description))
                <p class="t-body mt-10 max-w-measure text-ink" data-rise @contentLang($video, 'description')>{{ $video->description }}</p>
            @endif

            @if ($player['captions_url'] && $player['kind'] !== \App\Constants\VideoEmbed::KIND_FILE)
                <p class="mt-6" data-rise><x-external-link :href="$player['captions_url']" :label="__('Captions for this recording (WebVTT)')" /></p>
            @endif
        </div>

        @if ($related->isNotEmpty())
            <section class="mt-24" aria-labelledby="same-event">
                <h2 id="same-event" class="t-label text-accent-text" data-rise>{{ $pageCopy->text('videos', 'more_label') }}</h2>
                <hr class="rule-brass mt-4" data-rule>
                <ul class="mt-12 grid gap-x-6 gap-y-12 sm:grid-cols-2 lg:grid-cols-3" data-rise-group>
                    @foreach ($related as $other)
                        @php $url = route('videos.show', $other->slug); @endphp
                        <li>
                            <article class="media-card flex h-full flex-col gap-5">
                                <a href="{{ $url }}" class="media-card__media" tabindex="-1" aria-hidden="true">
                                    @if ($other->thumbnail())
                                        <x-photo :media="$other->thumbnail()" :aspect="\App\Constants\VideoEmbed::ASPECT" :captioned="false" sizes="(min-width: 1024px) 400px, (min-width: 640px) 50vw, 100vw" />
                                    @else
                                        <div class="media-card__placeholder glow-brass rounded-card" style="aspect-ratio: {{ \App\Constants\VideoEmbed::ASPECT }}"></div>
                                    @endif
                                </a>
                                <div class="flex flex-col gap-2">
                                    {{-- The event line of the recording above is not repeated on its other parts. --}}
                                    @unless (in_array($other->getKey(), $repeatedLabels, true))
                                        <x-video-label :video="$other" />
                                    @endunless
                                    <h3 class="font-display text-2xl font-light leading-snug text-ink" @contentLang($other)>
                                        <a href="{{ $url }}" class="text-ink">{{ $other->title }}</a>
                                    </h3>
                                </div>
                            </article>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <nav class="mt-20 border-t border-rule pt-8" aria-label="{{ __('More videos') }}">
            <a href="{{ route('videos') }}" class="link-meta">{{ $pageCopy->text('videos', 'back_label') }}</a>
        </nav>
    </article>
</x-layouts.public>
