{{--
    <x-lightbox :label="$album->title" />
    The object view: a native <dialog> driven by the Alpine component `lightbox` (resources/js/lightbox.js)
    on an ancestor. The photograph hangs large on evergreen; its museum label and credit sit to the side on
    desktop and below on mobile, the arrows under it at a fixed place. Keyboard: arrows move, Escape closes, Tab is trapped. Touch: swipe. Fades only.
--}}
@props(['label' => null])
<dialog
    x-ref="dialog"
    class="lightbox on-dark"
    aria-label="{{ $label ?? __('Photographs') }}"
    @close="onClose()"
    @keydown="onKeydown($event)"
    @click="onBackdropClick($event)"
    @touchstart.passive="onTouchStart($event)"
    @touchend.passive="onTouchEnd($event)"
>
    <div class="lightbox__inner" x-ref="inner">
        <div class="lightbox__bar">
            <p class="t-label text-accent-text" aria-live="polite" x-text="counter()"></p>
            <button type="button" x-ref="close" class="lightbox__control" @click="close()">
                <span class="t-label">{{ __('Close') }}</span>
                <svg class="h-3 w-3" viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1" aria-hidden="true" focusable="false"><path d="M1 1l10 10M11 1L1 11" /></svg>
            </button>
        </div>

        <figure class="lightbox__figure">
            <div class="lightbox__frame">
                <img
                    x-ref="image"
                    class="lightbox__image"
                    :class="[current.treatment, loaded ? 'is-loaded' : '']"
                    :src="current.src || null"
                    :srcset="current.srcset || null"
                    sizes="100vw"
                    :alt="current.alt || ''"
                    :width="current.width || null"
                    :height="current.height || null"
                    decoding="async"
                    @load="loaded = true"
                >
            </div>
            <figcaption class="lightbox__caption">
                {{-- The label holds a fixed height (scrolling if long), so the arrows below it keep their place between photographs. --}}
                <div class="lightbox__text">
                    <div class="museum-label museum-label--ivory">
                        <span class="museum-label__title" x-show="current.caption" x-text="current.caption"></span>
                        <span class="museum-label__meta smallcaps" x-show="current.meta" x-text="current.meta"></span>
                        <span class="museum-label__note" x-show="current.note" x-text="current.note"></span>
                    </div>
                    <p class="t-label text-accent-text" x-show="current.credit"><span class="sr-only">{{ __('Credit:') }} </span><span x-text="current.credit"></span></p>
                </div>
                <div class="lightbox__nav" x-show="items.length > 1">
                    <button type="button" class="lightbox__arrow lightbox__arrow--prev" @click="prev()">
                        <span class="sr-only">{{ __('Previous photograph') }}</span>
                        <svg class="rtl-mirror" viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1" aria-hidden="true" focusable="false"><path d="M8 1 3 6l5 5" /></svg>
                    </button>
                    <button type="button" class="lightbox__arrow lightbox__arrow--next" @click="next()">
                        <span class="sr-only">{{ __('Next photograph') }}</span>
                        <svg class="rtl-mirror" viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1" aria-hidden="true" focusable="false"><path d="m4 1 5 5-5 5" /></svg>
                    </button>
                </div>
            </figcaption>
        </figure>
    </div>
</dialog>
