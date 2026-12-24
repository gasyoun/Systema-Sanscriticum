// npm run build
// node --test tests/Browser/promo-courses-grid-pagination.spec.mjs
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { chromium } from 'playwright';

const url = 'http://courses-grid.test/promo';
const template = await readFile(new URL('../../resources/views/promo/blocks/courses_grid.blade.php', import.meta.url), 'utf8');
const markup = template.match(/<div x-show="totalPages > 1"[\s\S]+?(?=\n\s*@else)/)?.[0];
const state = template.match(/\bx-data="([^"]*)"\s*>/)?.[1];
assert.ok(markup && state, 'The fixture uses the real course grid pagination and Alpine state');
const build = process.env.VITE_BUILD_DIR ?? fileURLToPath(new URL('../../public/build/', import.meta.url));
const manifest = JSON.parse(await readFile(resolve(build, 'manifest.json'), 'utf8'));
const css = await readFile(resolve(build, manifest['resources/css/app.css'].file));
const alpine = await readFile(new URL('../../node_modules/alpinejs/dist/cdn.min.js', import.meta.url));

function fixture(pageSize) {
    const data = state.replace('{{ $perPage }}', pageSize).replace('{{ $landings->count() }}', '12');
    const cards = Array.from({ length: 12 }, (_, i) =>
        '<div class="fixture-card" x-show="Math.ceil((' + i + ' + 1) / perPage) === page">Курс ' + (i + 1) + '</div>').join('');

    return '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        + '<link rel="stylesheet" href="/app.css"><style>[x-cloak]{display:none!important}</style>'
        + '<script defer src="/alpine.js"></script><main class="container mx-auto px-4" x-data="'
        + data + '">' + cards + markup + '</main>';
}

test('promo course pagination keeps every page and both arrows within the viewport', async t => {
    const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined });
    const cases = [
        [320, 1, true], [390, 1, true], [1280, 1, true], [320, 6, true], [320, 1, false],
    ];

    try {
        for (const [width, pageSize, javaScriptEnabled] of cases) {
            await t.test(width + 'px, ' + pageSize + ' per page' + (javaScriptEnabled ? '' : ' without JavaScript'), async () => {
                const touch = width < 600;
                const page = await browser.newPage({ viewport: { width, height: 800 }, hasTouch: touch, javaScriptEnabled, serviceWorkers: 'block' });

                try {
                    await page.route('**/*', route => {
                        const request = route.request();
                        if (request.method() !== 'GET') return route.abort();
                        if (request.url() === url) return route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture(pageSize) });
                        if (request.url() === new URL('/app.css', url).href) return route.fulfill({ contentType: 'text/css', body: css });
                        if (request.url() === new URL('/alpine.js', url).href) return route.fulfill({ contentType: 'application/javascript', body: alpine });
                        return route.abort();
                    });
                    assert.equal((await page.goto(url)).status(), 200);
                    const pager = page.locator('div[x-show="totalPages > 1"]');
                    const cards = page.locator('.fixture-card').filter({ visible: true });
                    if (!javaScriptEnabled) {
                        assert.equal(await pager.isVisible(), false);
                        assert.equal(await cards.count(), 12);
                        return;
                    }

                    await pager.waitFor({ state: 'visible' });
                    const buttons = pager.getByRole('button');
                    const count = 12 / pageSize;
                    assert.equal(await buttons.count(), count + 2);
                    const measured = await buttons.evaluateAll(controls => controls.map(button => {
                        const rect = button.getBoundingClientRect();
                        const hit = document.elementFromPoint((rect.left + rect.right) / 2, (rect.top + rect.bottom) / 2);

                        return { label: button.textContent.trim(), left: rect.left, right: rect.right,
                            width: rect.width, receivesPointer: button.contains(hit), focusable: button.tabIndex === 0 };
                    }));
                    assert.ok(measured.every(el => el.left >= 0 && el.right <= width),
                        'The pager controls extend beyond the viewport: ' + JSON.stringify(measured));
                    assert.ok(measured.every(el => el.receivesPointer && el.width >= 39));
                    assert.deepEqual(measured.slice(1, -1).map(el => el.label),
                        Array.from({ length: count }, (_, i) => String(i + 1)));
                    assert.ok(measured.slice(1, -1).every(el => el.focusable));

                    const previous = buttons.first();
                    const next = buttons.last();
                    const activate = button => touch ? button.tap() : button.click();
                    const waitForFirstCard = number => page.waitForFunction(label => {
                        const first = Array.from(document.querySelectorAll('.fixture-card'))
                            .find(card => getComputedStyle(card).display !== 'none');

                        return first?.textContent === label;
                    }, 'Курс ' + number, { timeout: 3000 });
                    assert.equal(await previous.isDisabled(), true);
                    await activate(next);
                    await waitForFirstCard(pageSize + 1);
                    await activate(previous);
                    await waitForFirstCard(1);
                    await buttons.nth(count).press('Enter');
                    await waitForFirstCard((count - 1) * pageSize + 1);
                    assert.equal(await next.isDisabled(), true);
                } finally {
                    await page.close();
                }
            });
        }
    } finally {
        await browser.close();
    }
});
