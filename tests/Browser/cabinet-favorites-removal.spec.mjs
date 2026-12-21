import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { chromium } from 'playwright';

const read = file => readFileSync(new URL('../../' + file, import.meta.url), 'utf8');
const script = read('resources/views/shop/partials/favorites-script.blade.php')
    .match(/<script>([\s\S]+?)<\/script>/u)?.[1];
const list = read('resources/views/student/partials/favorites-card.blade.php');
const state = list.match(/\bx-data="([^"]+)"/u)?.[1];
const listener = list.match(/\b(x-on:favorite-toggled\.document="[^"]+")/u)?.[1];
const heartClick = read('resources/views/shop/partials/favorite-heart.blade.php')
    .match(/\b(x-on:click\.prevent="[^"]+")/u)?.[1];
const alpine = read('node_modules/alpinejs/dist/cdn.min.js');
assert.ok(script && state && listener && heartClick);

test('cabinet hearts remove only a confirmed course or waitlist favorite', { timeout: 15000 }, async () => {
    const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
    try {
        const page = await browser.newPage();
        const keys = ['c:7', 'w:synthetic-waitlist', 'c:9', 'c:11'];
        const rows = keys.map(key => '<div data-favorite-row="' + key + '">' +
            '<button type="button" x-data=\'courseFavorite({ key: "' + key + '", active: true })\'' +
            ' ' + heartClick + ' :aria-busy="String(busy)" :aria-pressed="String(active)">Убрать</button></div>');
        await page.setContent('<!doctype html><meta name="csrf-token" content="fixture">' +
            '<main x-data="' + state + '" ' + listener + '>' + rows.join('') + '</main>');
        await page.evaluate(() => {
            window.requests = [];
            window.delivered = { document: [], window: [] };
            for (const [name, target] of [['document', document], ['window', window]]) {
                target.addEventListener('favorite-toggled', event => {
                    window.delivered[name].push({
                        ...event.detail,
                        row: event.target instanceof Element
                            ? event.target.closest('[data-favorite-row]')?.dataset.favoriteRow
                            : null,
                    });
                });
            }

            window.fetch = async (url, options) => {
                const body = JSON.parse(options.body);
                window.requests.push({ url, body });
                const oneTarget = Object.keys(body).length === 1;
                const success = oneTarget && (body.course_id === '7' || body.waitlist_slug === 'synthetic-waitlist');

                return new Response(JSON.stringify(success ? { ok: true, favorited: false } : { ok: false }), {
                    status: success ? 200 : 422,
                    headers: { 'Content-Type': 'application/json' },
                });
            };
        });
        await page.addScriptTag({ content: script.replace("{{ route('shop.favorites.toggle') }}", '/favorites/toggle') });
        await page.addScriptTag({ content: alpine });
        await page.locator('button[aria-pressed="true"]').first().waitFor();

        const row = key => page.locator('[data-favorite-row="' + key + '"]');
        const click = async (key, count) => {
            await row(key).locator('button').click();
            await page.waitForFunction(({ key, count }) => {
                const button = document.querySelector('[data-favorite-row="' + key + '"] button');
                return window.requests.length === count && (!button || button.getAttribute('aria-busy') === 'false');
            }, { key, count });
        };

        await click('c:7', 1);
        assert.deepEqual(await page.evaluate(() => window.requests[0]), {
            url: '/favorites/toggle', body: { course_id: '7' },
        });
        assert.equal(await row('c:7').count(), 0);
        assert.equal(await row('w:synthetic-waitlist').count(), 1);
        assert.equal(await row('c:11').count(), 1);

        await click('w:synthetic-waitlist', 2);
        assert.deepEqual(await page.evaluate(() => window.requests[1]), {
            url: '/favorites/toggle', body: { waitlist_slug: 'synthetic-waitlist' },
        });
        assert.equal(await row('w:synthetic-waitlist').count(), 0);
        assert.equal(await row('c:11').count(), 1);

        await click('c:9', 3);
        assert.equal(await row('c:9').locator('button').getAttribute('aria-pressed'), 'true');
        assert.equal(await row('c:11').count(), 1);
        const expected = [
            { key: 'c:7', favorited: false, row: 'c:7' },
            { key: 'w:synthetic-waitlist', favorited: false, row: 'w:synthetic-waitlist' },
        ];
        assert.deepEqual(await page.evaluate(() => window.delivered), { document: expected, window: expected });
    } finally {
        await browser.close();
    }
});
