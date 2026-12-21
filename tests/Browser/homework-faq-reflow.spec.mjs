// Run against a local Laravel application after npm run build (BASE_URL defaults to http://127.0.0.1:8000).
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { resolve, sep } from 'node:path';
import { chromium } from 'playwright';

const html = process.env.FAQ_RENDERED_HTML;
const origin = new URL(process.env.BASE_URL ?? (html ? 'http://localhost' : 'http://127.0.0.1:8000')).origin;
const build = resolve('public/build');
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });

try {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    await context.route('**/*', async route => {
        const { origin: source, pathname } = new URL(route.request().url());
        if (source !== origin) {
            await route.abort();
            return;
        }
        if (!html) {
            await route.continue();
            return;
        }
        if (pathname === '/faq/dz') {
            await route.fulfill({ contentType: 'text/html; charset=utf-8', body: await readFile(html) });
            return;
        }
        if (pathname.startsWith('/build/')) {
            const asset = resolve(build, pathname.slice('/build/'.length));
            if (asset.startsWith(build + sep)) {
                await route.fulfill({ path: asset });
                return;
            }
        }
        await route.abort();
    });
    const page = await context.newPage();

    for (const [width, fontSize] of [[320, 20], [390, 24], [390, 32], [1280, 16]]) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto(origin + '/faq/dz');
        const table = page.locator('h2').filter({ hasText: /^Статусы$/ }).locator('+ div table');
        await table.waitFor();
        await page.addStyleTag({ content: 'html { font-size: ' + fontSize + 'px; }' });
        await page.evaluate(() => document.fonts.ready);
        const metrics = await table.evaluate(el => ({
            available: el.parentElement.clientWidth,
            needed: Math.ceil(el.getBoundingClientRect().width),
            rows: el.rows.length,
            clipped: [...el.querySelectorAll("td")].some(cell => cell.scrollWidth > cell.clientWidth + 1),
        }));
        assert.equal(metrics.rows, 4);
        assert.equal(metrics.clipped, false, "Cell content overflows at " + width + "px / " + fontSize + "px");
        assert.ok(metrics.available > 200 && metrics.available < width);
        assert.ok(metrics.needed <= metrics.available + 1,
            width + 'px / ' + fontSize + 'px: needs ' + metrics.needed + 'px, available ' + metrics.available + 'px');
        console.log(width + 'px / ' + fontSize + 'px: ' + metrics.needed + 'px of ' + metrics.available + 'px');
    }
} finally {
    await browser.close();
}
