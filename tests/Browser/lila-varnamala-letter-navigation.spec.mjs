import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const origin = 'http://localhost';
const url = origin + '/lila/varnamala/pilot/';
const types = { html: 'text/html; charset=utf-8', js: 'text/javascript; charset=utf-8', css: 'text/css' };
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });
after(() => browser.close());

test('native letter buttons expose one current letter on load, selection, and Next', async () => {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
    try {
        await context.route('**/*', async route => {
            const request = new URL(route.request().url());
            if (request.origin !== origin || !request.pathname.startsWith('/lila/')) return route.abort();
            const file = request.pathname.endsWith('/') ? request.pathname + 'index.html' : request.pathname;
            const contentType = types[file.split('.').at(-1)];
            if (!contentType) return route.abort();
            let body;
            try {
                body = await readFile(new URL('../../public' + file, import.meta.url));
            } catch (error) {
                if (error.code !== 'ENOENT') throw error;
                return route.abort();
            }
            return route.fulfill({ body, contentType });
        });
        const page = await context.newPage();
        page.setDefaultTimeout(4000);
        await page.goto(url);

        const strip = page.getByRole('group', { name: 'akṣara', exact: true });
        assert.equal(await strip.count(), 1);
        assert.equal(await page.getByRole('tablist').count(), 0);
        assert.equal(await strip.getByRole('button').count(), 10);
        const first = strip.getByRole('button', { name: 'a', exact: true });
        const second = strip.getByRole('button', { name: 'ā', exact: true });
        const third = strip.getByRole('button', { name: 'i', exact: true });
        const next = page.getByRole('button', { name: 'Следующая', exact: true });
        const focused = locator => locator.evaluate(el => el === document.activeElement);

        async function assertCurrent(name) {
            const current = strip.locator('[aria-current]');
            assert.equal(await current.count(), 1);
            assert.equal(await current.getAttribute('aria-current'), 'true');
            assert.equal(await current.getAttribute('aria-label'), name);
            assert.equal(await strip.locator('.is-active').getAttribute('aria-label'), name);
        }
        async function tabTo(locator, limit) {
            for (let i = 0; i < limit && !await focused(locator); i++) await page.keyboard.press('Tab');
            assert.equal(await focused(locator), true);
        }

        await assertCurrent('a');
        await tabTo(first, 5);
        await page.keyboard.press('Tab');
        assert.equal(await focused(second), true);
        await assertCurrent('a');
        await page.keyboard.press('Enter');
        await assertCurrent('ā');

        await page.keyboard.press('Tab');
        assert.equal(await focused(third), true);
        await page.keyboard.press('Space');
        await assertCurrent('i');
        await page.keyboard.press('Space');
        await assertCurrent('i');

        await tabTo(next, 14);
        await page.keyboard.press('Enter');
        await assertCurrent('u');
        assert.equal(await focused(next), true);
    } finally {
        await context.close();
    }
});
