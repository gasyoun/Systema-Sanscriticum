// npm run build && node --test tests/Browser/marathon-day-label-contrast.spec.mjs
// Test only the public program day labels, using an in-memory guest GET and local Vite assets.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const url = 'https://audit.test/online/konsultaciya';
const fixture = fileURLToPath(new URL('fixtures/marathon-day-label-contrast-fixture.php', import.meta.url));
const root = fileURLToPath(new URL('../../', import.meta.url));
const build = new URL('../../public/build/assets/', import.meta.url);

function renderGuest() {
    const views = mkdtempSync(join(tmpdir(), 'marathon-day-label-views-'));
    try {
        const php = process.env.PHP_BIN || 'php';
        const phpArgs = process.env.PHP_INI ? ['-c', process.env.PHP_INI] : [];
        return execFileSync(php, [...phpArgs, fixture], {
            cwd: root,
            encoding: 'utf8',
            timeout: 30_000,
            env: {
                PATH: process.env.PATH,
                LD_LIBRARY_PATH: process.env.LD_LIBRARY_PATH,
                SystemRoot: process.env.SystemRoot,
                APP_ENV: 'testing',
                APP_URL: 'https://audit.test',
                APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
                DB_CONNECTION: 'sqlite',
                DB_DATABASE: ':memory:',
                CACHE_DRIVER: 'array',
                SESSION_DRIVER: 'array',
                MAIL_MAILER: 'array',
                QUEUE_CONNECTION: 'sync',
                LOG_CHANNEL: 'stderr',
                VIEW_COMPILED_PATH: views,
            },
        });
    } finally {
        rmSync(views, { recursive: true, force: true });
    }
}

function inspect(label) {
    return label.evaluate(el => {
        const style = getComputedStyle(el);
        const box = el.getBoundingClientRect();
        // Canvas converts computed OKLCH colors to sRGB before WCAG luminance.
        const ctx = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
        function luminance(cssColor) {
            ctx.fillStyle = cssColor;
            ctx.fillRect(0, 0, 1, 1);
            const rgb = [...ctx.getImageData(0, 0, 1, 1).data].slice(0, 3);

            return rgb.reduce((sum, channel, index) => {
                const c = channel / 255;
                return sum + (c <= .04045 ? c / 12.92 : ((c + .055) / 1.055) ** 2.4)
                    * [.2126, .7152, .0722][index];
            }, 0);
        }

        const text = luminance(style.color);
        const background = luminance(style.backgroundColor);

        return {
            foreground: style.color,
            background: style.backgroundColor,
            ratio: (Math.max(text, background) + .05) / (Math.min(text, background) + .05),
            left: box.left,
            right: box.right,
            viewport: document.documentElement.clientWidth,
        };
    });
}

test('the public program day labels have AA contrast on narrow screens', async t => {
    const html = renderGuest();
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH || undefined });
    try {
        for (const width of [320, 390]) {
            await t.test(`${width}px`, async scenario => {
                const context = await browser.newContext({
                    javaScriptEnabled: false,
                    viewport: { width, height: 900 },
                    isMobile: true,
                    hasTouch: true,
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
                    await page.goto(url);
                    await page.evaluate(() => document.fonts.ready);
                    const program = page.getByRole('region', { name: 'Вводные материалы', exact: true });
                    const readings = [];
                    for (const day of ['1', '2']) {
                        assert.equal(await program.getByText(new RegExp(`^День ${day} —`)).count(), 1);
                        readings.push(await inspect(program.getByText(day, { exact: true })));
                    }
                    scenario.diagnostic(JSON.stringify({ width, readings }));
                    for (const result of readings) {
                        assert.equal(result.viewport, width);
                        assert.ok(result.left >= 0 && result.right <= width);
                        assert.ok(result.ratio >= 4.5, 'Day number text must reach 4.5:1 contrast');
                    }
                } finally {
                    await context.close();
                }
            });
        }
    } finally {
        await browser.close();
    }
});
