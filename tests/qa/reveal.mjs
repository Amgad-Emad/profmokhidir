/*
 | Scroll reveals never leave content hidden: each public page is scrolled down with the
 | mouse wheel like a visitor, and every element that rises into view ([data-rise] and the
 | children of [data-rise-group]) must be shown once it has been on screen for a moment.
 | A long group (an album wall taller than the screen) is the case this guards: it can never
 | be 15% in view at once, so it must reveal child by child.
 |
 |   npm run qa:reveal
 |
 | Environment: REVEAL_BASE_URL (default https://profmokhidir.test), REVEAL_PAGES=/,/pictures
 | to limit the pages (each album linked from /pictures is added), REVEAL_CHANNEL=chromium to
 | use Playwright's bundled Chromium instead of Google Chrome, REVEAL_EXECUTABLE_PATH to launch
 | a browser at that path instead. Exit code 1 when anything fails.
 */
import { chromium } from 'playwright';

const BASE = (process.env.REVEAL_BASE_URL ?? 'https://profmokhidir.test').replace(/\/$/, '');
const PAGES = (process.env.REVEAL_PAGES ?? '/,/about,/cv,/publications,/awards,/pictures,/teaching,/videos,/other').split(',');
const STEP = 700;
const SETTLE_MS = 1600;

const browser = await chromium.launch(process.env.REVEAL_EXECUTABLE_PATH
    ? { executablePath: process.env.REVEAL_EXECUTABLE_PATH }
    : { channel: process.env.REVEAL_CHANNEL ?? 'chrome' });
const page = await (await browser.newContext({ viewport: { width: 1280, height: 900 }, ignoreHTTPSErrors: true })).newPage();
const failures = [];

async function albums() {
    await page.goto(`${BASE}/pictures`, { waitUntil: 'networkidle' });
    return page.locator('main a[href*="/pictures/"]').evaluateAll((links) => [...new Set(links.map((a) => new URL(a.href).pathname))]);
}

async function check(path) {
    await page.goto(BASE + path, { waitUntil: 'networkidle' });
    await page.mouse.move(640, 450);

    // Scroll down a screen at a time and look at what is on screen once it settles. Reaching the end
    // of the page reveals everything left, so only positions short of the end prove anything.
    for (;;) {
        const atEnd = await page.evaluate(() => window.scrollY + window.innerHeight >= document.documentElement.scrollHeight - 1);
        if (atEnd) break;

        await page.mouse.wheel(0, STEP);
        await page.waitForTimeout(SETTLE_MS);
        const { y, hidden } = await page.evaluate(() => ({
            y: Math.round(window.scrollY),
            hidden: [...document.querySelectorAll('[data-rise], [data-rise-group] > *')]
                .filter((el) => {
                    const box = el.getBoundingClientRect();
                    // Fully on screen, clear of the bottom 8% the reveal waits for.
                    return box.height > 0 && box.top >= 0 && box.bottom <= window.innerHeight * 0.9 && getComputedStyle(el).opacity === '0';
                })
                .map((el) => `${el.tagName.toLowerCase()}.${String(el.className).split(' ')[0]}`),
        }));
        if (hidden.length) failures.push(`${path} at ${y}px: ${hidden.length} element(s) still hidden (${hidden.slice(0, 3).join(', ')})`);
    }
}

for (const path of [...PAGES, ...(PAGES.includes('/pictures') ? await albums() : [])]) {
    await check(path);
    console.log(`checked ${path}`);
}

await browser.close();

if (failures.length) {
    console.error(failures.join('\n'));
    process.exit(1);
}
console.log('Every revealed element shows once in view.');
