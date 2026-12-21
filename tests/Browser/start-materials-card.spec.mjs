// npm run build && node --test tests/Browser/start-materials-card.spec.mjs
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { chromium } from 'playwright';

const read = (file) => readFileSync(new URL('../../' + file, import.meta.url), 'utf8');
const blade = read('resources/views/shop/start.blade.php');
const outer = blade.match(/<div class="min-h-screen [^"]*">/u)?.[0];
const container = blade.match(/<div class="max-w-5xl [^"]*">/u)?.[0];
const block = blade.match(/<section[^>]*data-analytics="onramp-materials"[\s\S]+?<\/section>/u)?.[0];
assert.ok(outer && container && block, 'Missing the start page layout or materials card');

const manifest = JSON.parse(read('public/build/manifest.json'));
const css = read('public/build/' + manifest['resources/css/app.css'].file);
const origin = 'https://route.test';
const entry = '/online/s-chego-nachat';
const materials = '/online/materialy';
const card = '[data-analytics="onramp-materials"] > a';
const html = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' +
    '<link rel="stylesheet" href="/fixture.css">' + outer + container +
    block.replace("{{ route('shop.materials') }}", materials) + '</div></div>';

async function useStart(check) {
    const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
    try {
        const context = await browser.newContext({
            viewport: { width: 320, height: 760 },
            isMobile: true,
            hasTouch: true,
            serviceWorkers: 'block',
        });
        const page = await context.newPage();
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin !== origin || route.request().method() !== 'GET') return route.abort();
            if (url.pathname === entry) return route.fulfill({ contentType: 'text/html', body: html });
            if (url.pathname === '/fixture.css') return route.fulfill({ contentType: 'text/css', body: css });
            if (url.pathname === materials) return route.fulfill({ contentType: 'text/html', body: '<!doctype html><meta charset="utf-8"><h1>Материалы</h1>' });
            return route.abort();
        });

        await page.goto(origin + entry);
        await check(page, page.locator(card));
    } finally {
        await browser.close();
    }
}

test('the card keeps its description and call to action within 320px when text is enlarged', { timeout: 12000 }, async () => {
    await useStart(async (page, link) => {
        for (const size of [100, 150, 200]) {
            await page.evaluate(percent => { document.documentElement.style.fontSize = percent + '%'; }, size);
            const measured = await link.evaluate(element => {
                const container = element.getBoundingClientRect();
                const contents = [element.querySelector('h2'), element.querySelector('p'), element.lastElementChild];
                const overflow = contents.filter(content => {
                    const words = document.createRange();
                    words.selectNodeContents(content);
                    return [...words.getClientRects()].some(rect =>
                        rect.left < container.left - 1 || rect.right > container.right + 1,
                    );
                }).map(content => content.textContent.trim());
                return { overflow };
            });
            assert.deepEqual(measured.overflow, [], 'Clipped content with ' + size + '% text size');
        }
    });
});

test('the mobile materials link remains focus-visible and navigates with Enter', { timeout: 12000 }, async () => {
    await useStart(async (page, link) => {
        await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
        await page.keyboard.press('Tab');
        assert.equal(await link.evaluate(element => element === document.activeElement && element.matches(':focus-visible')), true);
        await page.keyboard.press('Enter');
        await page.waitForURL(origin + materials);
        await page.getByRole('heading', { name: 'Материалы' }).waitFor({ state: 'visible', timeout: 2500 });
    });
});
