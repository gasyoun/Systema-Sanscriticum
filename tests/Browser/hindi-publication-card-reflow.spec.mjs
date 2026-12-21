// Build Vite, then run: node --test tests/Browser/hindi-publication-card-reflow.spec.mjs
// The fixture boots Laravel with a new in-memory SQLite database. Chromium replays
// its real guest-GET HTML and local build assets offline; it never opens any URL externally.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const url = 'https://publication.test/hindi-publication-fixture';
const bookTitle = 'Хинди. Начальный курс: Костина, Кокова, Рудин';
const articleTitle = 'Длинное название второй публикации для проверки прежнего трёхстрочного отображения статьи';
const fixture = fileURLToPath(new URL('fixtures/hindi-publication-card-fixture.php', import.meta.url));
const root = fileURLToPath(new URL('../../', import.meta.url));
const build = new URL('../../public/build/assets/', import.meta.url);
const phpArgs = process.env.PHP_INI ? ['-c', process.env.PHP_INI, fixture] : [fixture];
const views = mkdtempSync(join(tmpdir(), 'hindi-publication-views-'));
let html;
try {
    html = execFileSync(process.env.PHP_BIN || 'php', phpArgs, {
        cwd: root,
        encoding: 'utf8',
        timeout: 30_000,
        env: {
            PATH: process.env.PATH,
            LD_LIBRARY_PATH: process.env.LD_LIBRARY_PATH,
            SystemRoot: process.env.SystemRoot,
            APP_ENV: 'testing',
            APP_URL: 'https://publication.test',
            APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
            DB_CONNECTION: 'sqlite',
            DB_DATABASE: ':memory:',
            CACHE_DRIVER: 'array',
            LOG_CHANNEL: 'stderr',
            SESSION_DRIVER: 'array',
            VIEW_COMPILED_PATH: views,
            MAIL_MAILER: 'array',
            QUEUE_CONNECTION: 'sync',
        },
    });
} finally {
    rmSync(views, { recursive: true, force: true });
}

function measure(heading) {
    return heading.evaluate(el => {
        const bounds = el.getBoundingClientRect();
        const text = document.createRange();
        text.selectNodeContents(el);
        const lines = [...text.getClientRects()].filter(rect => rect.width > 0);
        const css = getComputedStyle(el);

        return {
            width: el.clientWidth,
            scrollWidth: el.scrollWidth,
            height: el.clientHeight,
            scrollHeight: el.scrollHeight,
            visible: lines.length > 0 && lines.every(rect =>
                rect.left >= bounds.left - 1 && rect.right <= bounds.right + 1
                && rect.top >= bounds.top - 1 && rect.bottom <= bounds.bottom + 1),
            clamp: css.webkitLineClamp,
            wrap: css.overflowWrap,
            left: bounds.left,
            right: bounds.right,
            viewport: document.documentElement.clientWidth,
            pageWidth: document.documentElement.scrollWidth,
        };
    });
}

test('the Hindi textbook title stays readable without changing other publication cards', async t => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH || undefined });
    try {
        for (const width of [320, 390, 1280]) {
            await t.test(`${width}px`, async scenario => {
                const context = await browser.newContext({
                    viewport: { width, height: 900 },
                    isMobile: width < 500,
                    hasTouch: width < 500,
                    javaScriptEnabled: false,
                    serviceWorkers: 'block',
                });
                try {
                    const page = await context.newPage();
                    await page.route('**/*', route => {
                        const request = route.request();
                        if (request.method() !== 'GET') return route.abort();
                        const address = new URL(request.url());
                        if (address.href === url) return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
                        const match = address.pathname.match(/^\/build\/assets\/([\w.-]+\.(css|woff2?))$/);
                        if (address.origin !== new URL(url).origin || !match) return route.abort();
                        const asset = new URL(match[1], build);
                        if (!existsSync(asset)) return route.abort();
                        return route.fulfill({
                            contentType: match[2] === 'css' ? 'text/css; charset=utf-8' : `font/${match[2]}`,
                            body: readFileSync(asset),
                        });
                    });
                    await page.goto(url, { waitUntil: 'load' });
                    await page.evaluate(() => document.fonts.ready);

                    const book = page.getByRole('heading', { name: bookTitle, exact: true });
                    const article = page.getByRole('heading', { name: articleTitle, exact: true });
                    const bookLayout = await measure(book);
                    assert.equal(bookLayout.viewport, width);
                    scenario.diagnostic(JSON.stringify({ width, bookLayout }));
                    assert.equal(bookLayout.visible, true, 'All textbook title lines must be visible');
                    assert.equal(bookLayout.clamp, 'none');
                    assert.equal(bookLayout.wrap, 'break-word');
                    assert.ok(bookLayout.scrollWidth <= bookLayout.width + 1);
                    assert.ok(bookLayout.scrollHeight <= bookLayout.height + 1);
                    assert.ok(bookLayout.left >= 0 && bookLayout.right <= width, 'Textbook title stays inside the viewport');
                    assert.equal(await book.evaluate(el => el.closest('a') === null), true);
                    assert.equal((await measure(article)).clamp, '3');
                    const articleLink = await article.evaluate(el => {
                        const link = el.closest('a');
                        return [link?.getAttribute('href'), link?.target, link?.rel];
                    });
                    assert.deepEqual(articleLink, ['https://publisher.test/catalog/article', '_blank', 'noopener noreferrer']);
                } finally {
                    await context.close();
                }
            });
        }
    } finally {
        await browser.close();
    }
});
