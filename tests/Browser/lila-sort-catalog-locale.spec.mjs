import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const origin = 'http://localhost';
const main = origin + '/lila/';
const sort = main + 'sort/';
const paths = ['vowel-length/', 'genders/', 'noun-pronoun/', 'verb-person-number/', 'generator/'];
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });
after(() => browser.close());

for (const localeAvailable of [true, false]) {
    test('sorting catalogue after selecting EN, locale asset ' + (localeAvailable ? 'available' : '503'), async () => {
        const context = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
        try {
            const page = await context.newPage();
            page.setDefaultTimeout(4000);
            let blockLocale = false;
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await context.route('**/*', async route => {
                const url = new URL(route.request().url());
                if (url.origin !== origin || !url.pathname.startsWith('/lila/') ||
                    url.pathname === '/lila/telemetry.js') return route.abort();
                if (blockLocale && url.pathname === '/lila/locale.js') {
                    return route.fulfill({ status: 503, body: '' });
                }
                const file = url.pathname.endsWith('/') ? url.pathname + 'index.html' : url.pathname;
                const types = { html: 'text/html; charset=utf-8', js: 'text/javascript; charset=utf-8' };
                const contentType = types[file.split('.').at(-1)];
                if (!contentType) return route.abort();
                return route.fulfill({
                    body: await readFile(new URL('../../public' + file, import.meta.url)),
                    contentType,
                });
            });
            await page.goto(main);
            await Promise.all([
                page.waitForEvent('load'),
                page.getByRole('button', { name: 'EN', exact: true }).click(),
            ]);
            blockLocale = !localeAvailable;
            await page.locator('a[href="sort/"]').click();
            assert.equal(page.url(), sort);
            assert.equal(await page.locator('html').getAttribute('lang'), localeAvailable ? 'en' : 'ru');
            assert.equal(await page.locator('h1').innerText(), localeAvailable ? 'Sorting exercises' : 'Упражнения-сортировки');
            assert.deepEqual(await page.locator('a.card').evaluateAll(cards => cards.map(a => a.getAttribute('href'))), paths);
            if (localeAvailable) {
                assert.equal(await page.title(), 'Sanskrit · Sorting exercises');
                assert.deepEqual(await page.locator('.card h2').allTextContents(), [
                    'Short and long vowels', 'Noun genders', 'Nouns and pronouns',
                    'Verb conjugation: person and number', 'Sorting exercise generator',
                ]);
                assert.ok((await page.locator('.card p:not(.deva), .card .tag, footer').allTextContents())
                    .every(text => !/\p{Script=Cyrillic}/u.test(text)));
            }

            const back = page.getByRole('link', { name: localeAvailable ? /All exercises/ : /Все упражнения/ });
            assert.equal(await back.getAttribute('href'), '../');
            blockLocale = false;
            await back.click();
            assert.equal(page.url(), main);
            assert.equal(await page.getByRole('button', { name: 'EN', exact: true }).getAttribute('aria-pressed'), 'true');
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });
}
