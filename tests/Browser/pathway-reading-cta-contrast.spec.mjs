// npm run build && node --test tests/Browser/pathway-reading-cta-contrast.spec.mjs
// Render one normal guest GET using empty SQLite memory and replay HTML/Vite assets offline.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const url = 'https://audit.test/online/put';
const fixture = fileURLToPath(new URL('fixtures/pathway-reading-cta-contrast-fixture.php', import.meta.url));
const root = fileURLToPath(new URL('../../', import.meta.url));
const build = new URL('../../public/build/assets/', import.meta.url);

function renderGuest() {
    const views = mkdtempSync(join(tmpdir(), 'pathway-cta-views-'));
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

function inspect(link) {
    return link.evaluate(el => {
        const style = getComputedStyle(el);
        const box = el.getBoundingClientRect();
        // Composite backgrounds first: the previous hover color was translucent.
        const ctx = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
        const backgrounds = [];
        for (let node = el; node; node = node.parentElement) {
            backgrounds.push(getComputedStyle(node).backgroundColor);
        }
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, 1, 1);
        for (const color of backgrounds.reverse()) {
            ctx.fillStyle = color;
            ctx.fillRect(0, 0, 1, 1);
        }
        const bg = [...ctx.getImageData(0, 0, 1, 1).data].slice(0, 3);
        ctx.fillStyle = style.color;
        ctx.fillRect(0, 0, 1, 1);
        const fg = [...ctx.getImageData(0, 0, 1, 1).data].slice(0, 3);
        const luminance = rgb => rgb.reduce((sum, channel, index) => {
            const c = channel / 255;
            return sum + (c <= .04045 ? c / 12.92 : ((c + .055) / 1.055) ** 2.4) * [.2126, .7152, .0722][index];
        }, 0);
        const t = luminance(fg), b = luminance(bg);
        return {
            fg, bg, ratio: (Math.max(t, b) + .05) / (Math.min(t, b) + .05),
            left: box.left, right: box.right, height: box.height,
            focused: el.matches(':focus-visible'), hovered: el.matches(':hover'),
            viewport: document.documentElement.clientWidth,
        };
    });
}

test('the reading pathway CTA stays legible at 320px and 390px', async t => {
    const html = renderGuest();
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH || undefined });
    try {
        for (const [width, touch] of [[320, true], [390, true], [390, false]]) {
            await t.test(`${width}px / ${touch ? 'touch' : 'pointer'}`, async scenario => {
                const context = await browser.newContext({
                    javaScriptEnabled: false, viewport: { width, height: 900 }, isMobile: touch,
                    hasTouch: touch, serviceWorkers: 'block', reducedMotion: 'reduce',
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
                    const card = page.locator('[data-pathway-track="letters"]');
                    assert.equal(await card.getByRole('heading', { name: 'Письмо и чтение', exact: true }).count(), 1);
                    const link = card.getByRole('link', { name: 'Курсы с нуля', exact: true });
                    assert.equal(await link.getAttribute('href'), '/online/uroven/beginner');
                    const states = [await inspect(link)];
                    for (let i = 0; i < 50 && !await link.evaluate(el => el === document.activeElement); i++) {
                        await page.keyboard.press('Tab');
                    }
                    const focus = await inspect(link);
                    assert.equal(focus.focused, true);
                    states.push(focus);
                    if (!touch) {
                        await link.hover();
                        await link.evaluate(el => Promise.all(el.getAnimations().map(anim => anim.finished)));
                        const hover = await inspect(link);
                        assert.equal(hover.hovered, true);
                        states.push(hover);
                    }
                    scenario.diagnostic(JSON.stringify({ width, touch, states }));
                    for (const state of states) {
                        assert.equal(state.viewport, width);
                        assert.ok(state.left >= 0 && state.right <= width && state.height >= 44);
                        assert.ok(state.ratio >= 4.5, 'The reading CTA must reach 4.5:1 contrast');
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
