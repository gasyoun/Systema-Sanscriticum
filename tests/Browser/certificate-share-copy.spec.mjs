// Run with: node --test tests/Browser/certificate-share-copy.spec.mjs
// Render the real share fragment against one synthetic certificate. All requests stay in Playwright.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const url = 'https://cert.test/verify/2026-LOCAL';
const initial = 'Скопировать ссылку';
const accepted = 'Скопировано';
const blade = readFileSync(new URL('../../resources/views/certificate/partials/share.blade.php', import.meta.url), 'utf8');
const html = '<!doctype html><meta charset="utf-8">' + blade.slice(blade.indexOf('<div'))
    .replaceAll('{{ $url }}', url)
    .replaceAll('{{ urlencode($url) }}', encodeURIComponent(url))
    .replace(/{{ http_build_query\([^\n]+?\) }}/g, 'url=' + encodeURIComponent(url));
assert.ok(!html.includes('{{'), 'Missing values for Blade fixture');
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH });
after(() => browser.close());

async function fixture(t, state) {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    t.after(() => context.close());
    await context.route('**/*', route => route.request().url() === url
        ? route.fulfill({ contentType: 'text/html; charset=utf-8', body: html })
        : route.abort());
    await context.addInitScript(mode => {
        window.copyWrites = [];
        window.pendingWrites = [];
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: mode === 'unavailable' ? undefined : {
                writeText(text) {
                    window.copyWrites.push(text);
                    if (mode === 'denied') return Promise.reject(new DOMException('Denied', 'NotAllowedError'));
                    if (mode === 'out-of-order') return new Promise((resolve, reject) => {
                        window.pendingWrites.push({ resolve, reject });
                    });
                    return Promise.resolve();
                },
            },
        });
    }, state);
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.clock.install();
    await page.goto(url);

    const button = page.locator('[data-copy-url]');
    const label = button.locator('.js-copy-label');
    const manual = page.locator('[data-copy-fallback] input[readonly]');
    assert.equal(await label.innerText(), initial);
    assert.equal(await manual.isVisible(), false);
    return { page, button, label, manual, errors };
}

for (const state of ['unavailable', 'denied']) {
    test('offers the exact URL for manual copying when clipboard is ' + state, async t => {
        const { page, button, label, manual, errors } = await fixture(t, state);

        await button.click();
        await page.clock.runFor(1);

        assert.equal(await manual.isVisible(), true);
        assert.equal(await manual.inputValue(), url);
        assert.equal(await manual.evaluate(e => e === document.activeElement && e.selectionEnd === e.value.length), true);
        assert.equal(await label.innerText(), initial);
        assert.deepEqual(await page.evaluate(() => window.copyWrites), state === 'denied' ? [url] : []);
        assert.deepEqual(errors, []);
    });
}

test('repeated copying resets the feedback timer and restores the original label', async t => {
    const { page, button, label, manual, errors } = await fixture(t, 'available');

    await button.click();
    assert.equal(await label.innerText(), accepted);
    await page.clock.runFor(500);
    await button.click();
    assert.equal(await label.innerText(), accepted);

    await page.clock.runFor(1600);
    const beforeLatestTimeout = await label.innerText();
    await page.clock.runFor(600);
    assert.deepEqual([beforeLatestTimeout, await label.innerText()], [accepted, initial]);
    assert.deepEqual(await page.evaluate(() => window.copyWrites), [url, url]);
    assert.equal(await manual.isVisible(), false);
    assert.deepEqual(errors, []);
});

test('a late rejection cannot replace a newer successful copy with manual instructions', async t => {
    const { page, button, label, manual, errors } = await fixture(t, 'out-of-order');

    await button.click();
    await button.click();
    await page.evaluate(() => {
        window.pendingWrites[1].resolve();
        window.pendingWrites[0].reject(new DOMException('Denied', 'NotAllowedError'));
    });
    await page.clock.runFor(1);

    assert.equal(await label.innerText(), accepted);
    assert.equal(await manual.isVisible(), false);
    assert.deepEqual(await page.evaluate(() => window.copyWrites), [url, url]);
    assert.deepEqual(errors, []);
});
