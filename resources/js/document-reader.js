/*
 | The on-site document reader (Alpine `documentReader`, documents/read.blade.php).
 | A PDF that is read on the site only is fetched as bytes from a short-lived
 | address bound to this session, then drawn page by page onto <canvas> with
 | PDF.js, with a text layer over each page so it can be read aloud, searched
 | and selected. Nothing here offers the file: no download, no print, no link to
 | the bytes, and the browser's own PDF viewer never opens.
 |
 | PDF.js (about 1 MB) is imported only on a reader page. Pages are drawn as they
 | scroll into view and let go when far away, so long documents stay light.
 | Keys: ← → (mirrored on right-to-left pages), Page Up/Down, Home, End, + and −.
 */
import { t } from './i18n';

const ZOOM_STEPS = [0.75, 1, 1.25, 1.5, 2];

export default function documentReader(config = {}) {
    // PDF.js objects stay in this closure: Alpine would wrap them in proxies and break them.
    let pdf = null;
    let lib = null;
    let observer = null;
    let ahead = null;
    let onScroll = null;
    const drawn = new Map();

    return {
        state: 'loading', // loading | ready | expired | error
        pageCount: 0,
        current: 1,
        zoomIndex: 1,
        announcement: '',
        stuck: false,

        get zoomLabel() {
            return `${Math.round(ZOOM_STEPS[this.zoomIndex] * 100)}%`;
        },

        get pageLabel() {
            return t(':current of :total', { current: this.current, total: this.pageCount });
        },

        async init() {
            try {
                lib = await import('pdfjs-dist');
                lib.GlobalWorkerOptions.workerSrc = config.worker;

                const headers = { Accept: 'application/pdf' };
                // The stream answers only the reader's own fetch, which carries this header.
                if (Array.isArray(config.header)) headers[config.header[0]] = config.header[1];
                const response = await fetch(config.url, { credentials: 'same-origin', cache: 'no-store', headers });

                if (response.status === 403 || response.status === 419) {
                    this.state = 'expired';
                    return;
                }

                if (!response.ok) throw new Error(`HTTP ${response.status}`);

                const data = new Uint8Array(await response.arrayBuffer());
                pdf = await lib.getDocument({
                    data,
                    isEvalSupported: false,
                    // Letters are drawn as shapes rather than loaded as web fonts: subsetted Office fonts
                    // that the browser refuses would otherwise fall back to the wrong letter widths.
                    disableFontFace: true,
                    disableRange: true,
                    disableStream: true,
                    disableAutoFetch: true,
                    cMapUrl: config.cmaps,
                    cMapPacked: true,
                    standardFontDataUrl: config.fonts,
                    wasmUrl: config.wasm,
                }).promise;

                this.pageCount = pdf.numPages;
                this.state = 'ready';
                await this.$nextTick();
                this.watchToolbar();
                this.observe();
                this.announce(t('Document ready, :count pages', { count: this.pageCount }));
            } catch (error) {
                console.error(error);
                this.state = 'error';
            }
        },

        destroy() {
            if (onScroll) window.removeEventListener('scroll', onScroll);
            observer?.disconnect();
            ahead?.disconnect();
            drawn.forEach((entry) => entry.task?.cancel());
            drawn.clear();
            pdf?.destroy();
            pdf = null;
        },

        /** Whether the toolbar is stuck under the masthead (its top at the header's current height), checked once per frame while scrolling. */
        watchToolbar() {
            let queued = false;
            const check = () => {
                queued = false;
                const toolbar = this.$refs.toolbar;
                if (!toolbar) return;
                const header = parseFloat(getComputedStyle(toolbar).insetBlockStart) || 0;
                this.stuck = toolbar.getBoundingClientRect().top <= header + 1 && window.scrollY > 0;
            };
            onScroll = () => {
                if (queued) return;
                queued = true;
                requestAnimationFrame(check);
            };
            window.addEventListener('scroll', onScroll, { passive: true });
            check();
        },

        observe() {
            observer?.disconnect();
            ahead?.disconnect();
            const visible = new Map();
            observer = new IntersectionObserver((entries) => {
                entries.forEach((entry) => {
                    const number = Number(entry.target.dataset.page);
                    if (entry.isIntersecting) {
                        this.draw(number, entry.target);
                        visible.set(number, entry.intersectionRatio);
                    } else {
                        visible.delete(number);
                    }
                });
                // The current page: the first one that fills a fair part of the screen.
                const shown = [...visible.entries()].filter(([, ratio]) => ratio >= 0.25).map(([number]) => number);
                if (shown.length) this.current = Math.min(...shown);
                this.releaseFarPages();
            }, { root: null, rootMargin: '0px', threshold: [0, 0.25, 0.5] });

            // Pages a little ahead are drawn before they scroll into view.
            ahead = new IntersectionObserver((entries) => {
                entries.forEach((entry) => entry.isIntersecting && this.draw(Number(entry.target.dataset.page), entry.target));
            }, { root: null, rootMargin: '800px 0px' });

            this.$refs.pages.querySelectorAll('[data-page]').forEach((page) => {
                observer.observe(page);
                ahead.observe(page);
            });
        },

        async draw(number, holder) {
            const scale = ZOOM_STEPS[this.zoomIndex];

            if (!pdf || drawn.get(number)?.scale === scale) return;
            drawn.get(number)?.task?.cancel();
            const entry = { scale, task: null };
            drawn.set(number, entry);
            // A draw is abandoned when the page was let go or redrawn at another size meanwhile.
            const stale = () => drawn.get(number) !== entry;

            try {
                const page = await pdf.getPage(number);
                if (stale()) return;

                const ratio = Math.min(window.devicePixelRatio || 1, config.maxPixelRatio || 2);
                const width = this.$refs.pages.clientWidth;
                const base = page.getViewport({ scale: 1 });
                const viewport = page.getViewport({ scale: (width / base.width) * scale });

                const canvas = document.createElement('canvas');
                canvas.width = Math.floor(viewport.width * ratio);
                canvas.height = Math.floor(viewport.height * ratio);
                canvas.style.width = `${Math.floor(viewport.width)}px`;
                canvas.style.height = `${Math.floor(viewport.height)}px`;
                canvas.setAttribute('aria-hidden', 'true');
                // Right-click "Save image as" would save a picture of the page: offer nothing.
                canvas.addEventListener('contextmenu', (event) => event.preventDefault());

                const text = document.createElement('div');
                text.className = 'textLayer';
                text.setAttribute('aria-label', t('Page :number', { number }));
                // PDF.js sizes and places the words from this scale (see document-reader.css).
                text.style.setProperty('--scale-factor', String(viewport.scale));

                entry.task = page.render({
                    canvas,
                    canvasContext: canvas.getContext('2d'),
                    viewport,
                    transform: ratio === 1 ? null : [ratio, 0, 0, ratio, 0, 0],
                });
                await entry.task.promise;
                if (stale()) return;

                holder.style.width = canvas.style.width;
                holder.style.height = canvas.style.height;
                holder.replaceChildren(canvas, text);

                const layer = new lib.TextLayer({ textContentSource: page.streamTextContent(), container: text, viewport });
                await layer.render();
                page.cleanup();
            } catch (error) {
                // A cancelled render is expected (scrolled away, or zoomed meanwhile).
                if (error?.name !== 'RenderingCancelledException') console.error(error);
            }
        },

        /** Let go of pages more than a few away from the one being read, so long documents stay light. */
        releaseFarPages() {
            [...drawn.keys()].forEach((number) => {
                if (Math.abs(number - this.current) > 3) {
                    this.release(number, this.$refs.pages.querySelector(`[data-page="${number}"]`));
                }
            });
        },

        release(number, holder) {
            const entry = drawn.get(number);
            if (!entry) return;
            entry.task?.cancel();
            drawn.delete(number);
            if (!holder) return;
            // Keep the space the page takes so the scroll position does not jump.
            const { width, height } = holder.style;
            holder.replaceChildren();
            holder.style.width = width;
            holder.style.height = height;
        },

        go(number) {
            const target = Math.max(1, Math.min(this.pageCount, number));
            this.current = target;
            this.$refs.pages.querySelector(`[data-page="${target}"]`)?.scrollIntoView({
                behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
                block: 'start',
            });
            this.announce(this.pageLabel);
        },

        next() {
            if (this.current < this.pageCount) this.go(this.current + 1);
        },

        previous() {
            if (this.current > 1) this.go(this.current - 1);
        },

        zoom(step) {
            const index = Math.max(0, Math.min(ZOOM_STEPS.length - 1, this.zoomIndex + step));
            if (index === this.zoomIndex) return;
            this.zoomIndex = index;
            drawn.forEach((entry) => entry.task?.cancel());
            drawn.clear();
            this.$refs.pages.querySelectorAll('[data-page]').forEach((holder) => {
                holder.replaceChildren();
                holder.style.width = '';
                holder.style.height = '';
            });
            this.observe();
            this.announce(t('Zoom :level', { level: this.zoomLabel }));
        },

        keydown(event) {
            if (this.state !== 'ready' || event.target.closest('input, textarea, select')) return;
            const rtl = getComputedStyle(this.$root).direction === 'rtl';
            const forward = rtl ? 'ArrowLeft' : 'ArrowRight';
            const back = rtl ? 'ArrowRight' : 'ArrowLeft';
            const map = {
                [forward]: () => this.next(),
                [back]: () => this.previous(),
                PageDown: () => this.next(),
                PageUp: () => this.previous(),
                Home: () => this.go(1),
                End: () => this.go(this.pageCount),
                '+': () => this.zoom(1),
                '=': () => this.zoom(1),
                '-': () => this.zoom(-1),
            };
            if ((event.ctrlKey || event.metaKey) && ['s', 'p'].includes(event.key.toLowerCase())) {
                // Save and Print would offer the page, not the document: say so instead.
                event.preventDefault();
                this.announce(t('This document can be read on the site only.'));
                return;
            }
            // Browser shortcuts (Alt+← back, Ctrl/Cmd and + to zoom the page) stay the browser's.
            if (event.altKey || event.ctrlKey || event.metaKey) return;
            const action = map[event.key];
            if (action) {
                event.preventDefault();
                action();
            }
        },

        announce(message) {
            this.announcement = '';
            requestAnimationFrame(() => (this.announcement = message));
        },

        reload() {
            window.location.reload();
        },
    };
}
