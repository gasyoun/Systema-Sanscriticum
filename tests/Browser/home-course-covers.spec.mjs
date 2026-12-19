// node tests/Browser/home-course-covers.spec.mjs (Playwright Chromium).
// Run the actual Blade fragments with synthetic cards and no network or accounts.
// LandingListingVisibilityTest separately checks the HTML rendered by GET /.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium } from 'playwright';

const blade = readFileSync(new URL('../../resources/views/main.blade.php', import.meta.url), 'utf8');
const header = blade.match(/<details [^>]*id="all-courses"[^>]*>\s*<summary[^>]*>.*?<\/summary>/s)?.[0];
const cover = blade.match(/<template data-course-cover>.*?<\/template>\s*<noscript>.*?<\/noscript>/s)?.[0];
const script = blade.match(/<script data-course-covers>.*?<\/script>/s)?.[0];
assert.ok(header && cover && script, 'Missing homepage catalog fragments');

const paths = ['/one.svg', '/two.svg'];
const cards = paths.map((src, index) => {
    const image = cover.replaceAll('{{ $imageUrl }}', src)
        .replaceAll('{{ $landing->storefrontTitle() }}', 'Course ' + index);
    return '<a href="/course-' + index + '">' + image + 'Course ' + index + '</a>';
}).join('');
const home = 'https://catalog.test/';
const browser = await chromium.launch();
try {
    for (const mode of ['Enter', 'Space', 'click', 'anchor', 'direct', 'open', 'no-js']) {
        const context = await browser.newContext({ javaScriptEnabled: mode !== 'no-js', serviceWorkers: 'block' });
        const page = await context.newPage();
        const requested = [];
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const start = mode === 'open' ? header.replace('<details ', '<details open ') : header;
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin + '/' !== home) return route.abort();
            if (url.pathname === '/') {
                return route.fulfill({ contentType: 'text/html', body:
                    '<!doctype html><meta charset="utf-8">' + start + cards + '</details>' +
                    '<a href="#all-courses">Catalog</a>' + script });
            }
            if (!paths.includes(url.pathname)) return route.abort();
            requested.push(url.pathname);
            return route.fulfill({ contentType: 'image/svg+xml',
                body: '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24"/>' });
        });

        await page.goto(home + (mode === 'direct' ? '#all-courses' : ''), { waitUntil: 'load' });
        const summary = page.locator('#all-courses > summary');
        const images = page.locator('#all-courses img');
        if (mode !== 'open' && mode !== 'direct') {
            assert.equal(await page.locator('#all-courses[open]').count(), 0, mode);
            if (mode !== 'no-js') {
                assert.deepEqual(requested, [], mode);
                assert.equal(await images.count(), 0, mode);
            }
            if (mode === 'anchor') await page.locator('a[href="#all-courses"]').click();
            else if (mode === 'click') await summary.click();
            else {
                await page.keyboard.press('Tab');
                assert.equal(await summary.evaluate(el => el === document.activeElement), true, mode);
                await page.keyboard.press(mode === 'no-js' ? 'Enter' : mode);
            }
        }

        await images.last().waitFor({ state: 'visible', timeout: 3000 });
        assert.equal(await images.count(), paths.length, mode);
        assert.equal(await page.locator('a[href="/course-0"]').isVisible(), true, mode);
        await images.evaluateAll(nodes => Promise.all(nodes.map(img => img.decode())));
        assert.deepEqual(await images.evaluateAll(nodes => nodes.map(img => img.naturalWidth)), [24, 24], mode);
        assert.deepEqual(requested.slice().sort(), paths, mode);

        const first = await images.first().elementHandle();
        await summary.click();
        await images.first().waitFor({ state: 'hidden', timeout: 3000 });
        await summary.click();
        await images.first().waitFor({ state: 'visible', timeout: 3000 });
        assert.equal(await first.evaluate(el => el.isConnected), true, mode);
        assert.equal(await images.count(), paths.length, mode);
        assert.deepEqual(requested.sort(), paths, mode);
        assert.deepEqual(errors, [], mode);
        await context.close();
        console.log('OK:', mode);
    }
} finally {
    await browser.close();
}
