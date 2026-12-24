import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const root = fileURLToPath(new URL('../..', import.meta.url));
const fixture = fileURLToPath(new URL('./fixtures/recorded-course-carousel-focus-fixture.php', import.meta.url));
const origin = 'http://localhost';
const pageUrl = origin + '/__synthetic/recorded-course-carousel-focus';

async function withCarousel({ width, variant, javaScriptEnabled = true }, check) {
    const cache = mkdtempSync(join(tmpdir(), 'recorded-carousel-views-'));
    const browser = await chromium.launch({
        executablePath: process.env.CHROMIUM_PATH,
        args: ['--no-sandbox'],
    });
    try {
        const html = execFileSync(process.env.PHP_BINARY || 'php', [
            ...(process.env.PHP_INI ? ['-c', process.env.PHP_INI] : []),
            fixture, variant,
        ], {
            cwd: root,
            env: {
                ...process.env,
                APP_ENV: 'testing',
                APP_CONFIG_CACHE: join(cache, 'config.php'),
                CACHE_DRIVER: 'array',
                CACHE_STORE: 'array',
                DB_CONNECTION: 'sqlite',
                DB_URL: '',
                DB_DATABASE: ':memory:',
                MAIL_MAILER: 'array',
                SESSION_DRIVER: 'array',
                VIEW_COMPILED_PATH: cache,
            },
        });
        const context = await browser.newContext({
            javaScriptEnabled,
            serviceWorkers: 'block',
            viewport: { width, height: 900 },
        });
        const gets = [];
        const nonGets = [];
        await context.route('**/*', (route) => {
            const request = route.request();
            const url = new URL(request.url());
            if (request.method() !== 'GET') {
                nonGets.push(request.method());
                return route.abort();
            }
            if (url.origin !== origin) return route.abort();
            gets.push(url.pathname);
            if (request.url() === pageUrl) {
                return route.fulfill({ contentType: 'text/html; charset=UTF-8', body: html });
            }
            if (url.pathname.startsWith('/build/assets/')) {
                return route.fulfill({ path: join(root, 'public', url.pathname) });
            }
            return route.abort();
        });
        const page = await context.newPage();
        page.setDefaultTimeout(5000);
        await page.goto(pageUrl);
        const carousel = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Курсы в записи' }) });
        await carousel.waitFor();
        if (javaScriptEnabled) {
            await page.waitForFunction(() => window.Alpine && document.querySelector('[x-data]')?._x_dataStack);
        }
        const hrefs = await carousel.locator('a[href*="/k/fixture-"]').evaluateAll((links) => links.map((link) => new URL(link.href).pathname));
        assert.deepEqual(hrefs, Array.from({ length: 12 }, (_, i) => '/k/fixture-' + (i + 1)));
        assert.equal(await carousel.getByRole('link', { name: 'Все курсы' }).getAttribute('href'), origin + '/online/format/recorded');
        await check(page, carousel);
        assert.equal(gets.filter((path) => !path.startsWith('/build/assets/')).length, 1);
        assert.deepEqual(nonGets, []);
    } finally {
        await browser.close();
        rmSync(cache, { force: true, recursive: true });
    }
}

async function assertCurrentPage(carousel, number) {
    const current = carousel.locator('button[aria-current="true"]');
    assert.equal(await current.count(), 1);
    assert.equal(await current.getAttribute('aria-label'), 'Страница ' + number);
}

async function currentFocus(page) {
    return await page.evaluate(() => document.activeElement?.getAttribute('aria-label')
        || document.activeElement?.getAttribute('href') || document.activeElement?.textContent.trim());
}

async function exposedCourse(page, number) {
    const client = await page.context().newCDPSession(page);
    try {
        const { nodes } = await client.send('Accessibility.getFullAXTree');
        const name = new RegExp(`Учебный курс ${number}(?: |$)`);
        return nodes.some((node) => !node.ignored && node.role?.value === 'link' && name.test(node.name?.value || ''));
    } finally {
        await client.detach();
    }
}

for (const [width, variant] of [[390, 'dark'], [1280, 'light']]) {
    test(`only the visible recorded courses enter the Tab order at ${width}px (${variant})`, async () => {
        await withCarousel({ width, variant }, async (page, carousel) => {
            assert.equal(await carousel.locator('a[href$="/k/fixture-7"]').evaluate((link) =>
                link.getBoundingClientRect().left >= link.closest('.overflow-hidden').getBoundingClientRect().right - 1), true);
            await carousel.locator('a[href$="/k/fixture-6"]').focus();
            await page.keyboard.press('Tab');
            assert.equal(await currentFocus(page), 'Страница 1');
            assert.equal(await exposedCourse(page, 7), false);
            await assertCurrentPage(carousel, 1);

            await carousel.getByRole('button', { name: 'Следующие курсы' }).focus();
            await page.keyboard.press('Enter');
            await page.keyboard.press('Tab');
            assert.equal(await currentFocus(page), origin + '/online/format/recorded');
            await page.keyboard.press('Tab');
            assert.equal(await currentFocus(page), origin + '/k/fixture-7');
            assert.equal(await exposedCourse(page, 1), false);
            assert.equal(await exposedCourse(page, 7), true);
            await assertCurrentPage(carousel, 2);

            await carousel.getByRole('button', { name: 'Страница 1' }).focus();
            await page.keyboard.press('Space');
            assert.equal(await currentFocus(page), 'Страница 1');
            assert.equal(await exposedCourse(page, 1), true);
            await assertCurrentPage(carousel, 1);
        });
    });
}

test('without JS, Tab skips the clipped courses and the recorded catalog link remains native', async () => {
    await withCarousel({ width: 390, variant: 'dark', javaScriptEnabled: false }, async (page, carousel) => {
        await carousel.locator('a[href$="/k/fixture-6"]').focus();
        await page.keyboard.press('Tab');
        assert.equal(await currentFocus(page), 'Страница 1');
        assert.equal(await exposedCourse(page, 7), false);
        await assertCurrentPage(carousel, 1);
    });
});
