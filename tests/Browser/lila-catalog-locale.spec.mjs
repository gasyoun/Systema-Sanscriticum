import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const origin = 'http://localhost';
const paths = [
    'varnamala/pilot/', 'sort/vowel-length/', 'match/iast-cyrillic/', 'match/kochergina-l1/',
    'sort/', 'match/', 'cloze/', 'ligatures/', 'table/', 'roots/',
];
const titles = [
    'Living akṣaras (varṇamālā)', 'Short and long vowels', 'IAST ↔ Cyrillic', 'Kochergina, Lesson 1',
    'Sorting into groups', 'Matching pairs', 'Fill in the blanks', 'Ligatures by frequency',
    'Paradigm tables', 'Roots by frequency',
];
const contentTypes = { html: 'text/html; charset=utf-8', js: 'text/javascript; charset=utf-8', css: 'text/css' };
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });

try {
    for (const localeAvailable of [true, false]) {
        const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
        const errors = [];
        const page = await context.newPage();
        page.on('pageerror', error => errors.push(error.message));
        await context.route('**/*', async route => {
            const url = new URL(route.request().url());
            if (url.origin !== origin || !url.pathname.startsWith('/lila/') ||
                /\/telemetry\.js$/.test(url.pathname)) {
                return route.abort();
            }
            if (!localeAvailable && url.pathname === '/lila/locale.js') {
                return route.fulfill({ status: 503, body: '' });
            }
            const asset = url.pathname.endsWith('/') ? url.pathname + 'index.html' : url.pathname;
            const type = contentTypes[asset.split('.').at(-1)];
            if (!type) return route.abort();
            const file = new URL('../../public' + asset, import.meta.url);
            try {
                return await route.fulfill({ body: await readFile(file), contentType: type });
            } catch (error) {
                if (error.code !== 'ENOENT') throw error;
                return route.abort();
            }
        });
        if (!localeAvailable) {
            await context.addInitScript(() => localStorage.setItem('sgx_locale_v1', 'en'));
        }
        await page.goto(origin + '/lila/');
        assert.equal(await page.locator('html').getAttribute('lang'), 'ru');
        const assertPaths = async () => assert.deepEqual(
            await page.locator('.grid a.card').evaluateAll(cards => cards.map(card => card.getAttribute('href'))),
            paths,
        );
        await assertPaths();
        assert.equal(await page.locator('h1').innerText(), 'Лила — игры-упражнения по санскриту');

        if (localeAvailable) {
            const selectLocale = async label => {
                await Promise.all([
                    page.waitForEvent('load'),
                    page.getByRole('button', { name: label, exact: true }).click(),
                ]);
            };
            await selectLocale('EN');
            assert.equal(await page.getByRole('button', { name: 'EN', exact: true }).getAttribute('aria-pressed'), 'true');
            assert.equal(await page.locator('html').getAttribute('lang'), 'en');
            assert.equal(await page.title(), 'Sanskrit · Lila');
            assert.equal(await page.locator('h1').innerText(), 'Lila: Sanskrit practice games');
            assert.deepEqual(await page.locator('.grid h2').allTextContents(), titles);
            const descriptions = await page.locator('.grid .card > p:not(.deva)').allTextContents();
            assert.equal(descriptions.length, 10);
            assert.ok(descriptions.every(text => !/\p{Script=Cyrillic}/u.test(text)));
            await assertPaths();

            await page.getByRole('link').filter({ has: page.getByRole('heading', { name: 'Ligatures by frequency' }) }).click();
            assert.equal(new URL(page.url()).pathname, '/lila/ligatures/');
            await page.locator('a[href="top-10/"]').click();
            assert.equal(new URL(page.url()).pathname, '/lila/ligatures/top-10/');
            assert.equal(await page.locator('h1').innerText(), 'Top-10 ligatures');
            await page.goBack();
            await page.goBack();
            assert.equal(await page.locator('html').getAttribute('lang'), 'en');
            await selectLocale('RU');
            assert.equal(await page.locator('html').getAttribute('lang'), 'ru');
            assert.equal(await page.locator('h1').innerText(), 'Лила — игры-упражнения по санскриту');
            await assertPaths();
        }
        assert.deepEqual(errors, []);
        await context.close();
    }
} finally {
    await browser.close();
}
