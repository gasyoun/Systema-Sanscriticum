// node --test tests/Browser/devanagari-reference-menu.spec.mjs
// Replay the shipped static course, with no LMS, accounts or external requests.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { chromium } from 'playwright';

const url = 'https://course.test/interactive/devanagari-de7107/';
const types = {
    'index.html': 'text/html',
    'course.css': 'text/css',
    'scorm.js': 'application/javascript',
    'data.js': 'application/javascript',
    'app.js': 'application/javascript',
};
const assets = Object.fromEntries(Object.keys(types).map(name => [
    name,
    readFileSync(new URL(`../../public/interactive/devanagari-de7107/${name}`, import.meta.url), 'utf8'),
]));

async function withReference(width, exercise) {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH || undefined });
    try {
        const context = await browser.newContext({ viewport: { width, height: 844 }, serviceWorkers: 'block' });
        await context.route('**/*', route => {
            const request = route.request();
            if (request.method() !== 'GET' || !request.url().startsWith(url)) return route.abort();
            const file = request.url().slice(url.length) || 'index.html';
            return Object.hasOwn(assets, file)
                ? route.fulfill({ contentType: `${types[file]}; charset=utf-8`, body: assets[file] })
                : route.abort();
        });

        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.goto(url + '#/ref/print');
        await page.getByRole('heading', { name: 'Прописи для печати', exact: true }).waitFor();
        await exercise(page);
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
}

const focused = locator => locator.evaluate(el => el === document.activeElement);

test('the closed mobile reference menu is skipped until it is opened', async () => {
    await withReference(390, async page => {
        const menu = page.getByRole('button', { name: 'Меню', exact: true });
        const print = page.getByRole('button', { name: /Печать/ });
        const sidebar = page.locator('#sidebar');

        await page.keyboard.press('Tab');
        assert.equal(await focused(menu), true);
        await page.keyboard.press('Tab');
        assert.equal(await focused(print), true, 'Tab must skip the off-screen closed menu');
        assert.equal(await sidebar.isVisible(), false);

        await page.keyboard.press('Shift+Tab');
        assert.equal(await focused(menu), true);
        await page.keyboard.press('Enter');
        await sidebar.waitFor({ state: 'visible' });

        const links = sidebar.getByRole('link');
        const alphabet = sidebar.getByRole('link', { name: 'Алфавит целиком', exact: true });
        const linkCount = await links.count();
        assert.ok(linkCount > 0);
        await page.keyboard.press('Tab');
        assert.equal(await focused(links.first()), true);
        for (let i = 1; i < linkCount && !await focused(alphabet); i += 1) {
            await page.keyboard.press('Tab');
        }
        assert.equal(await focused(alphabet), true);

        await page.keyboard.press('Enter');
        await page.waitForURL(/#\/ref\/alphabet$/);
        await page.getByRole('heading', { name: 'Алфавит целиком', exact: true }).waitFor();
        assert.equal(await sidebar.isVisible(), false);
    });
});

test('the desktop reference menu remains visible and keyboard reachable', async () => {
    await withReference(1280, async page => {
        const sidebar = page.getByRole('navigation', { name: 'Содержание курса', exact: true });
        assert.equal(await sidebar.isVisible(), true);
        await page.keyboard.press('Tab');
        assert.equal(await focused(sidebar.getByRole('link').first()), true);
    });
});
