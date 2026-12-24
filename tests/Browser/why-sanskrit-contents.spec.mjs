import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const url = 'http://article.test/articles/why-sanskrit.html';
const html = await readFile(new URL('../../public/articles/why-sanskrit.html', import.meta.url), 'utf8');
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });

try {
    for (const width of [320, 1280]) {
        for (const mode of ['no-js', 'no-observer', 'normal']) {
            const context = await browser.newContext({
                viewport: { width, height: 800 }, javaScriptEnabled: mode !== 'no-js', serviceWorkers: 'block',
            });
            await context.route('**/*', route => {
                if (route.request().url() === url && route.request().method() === 'GET') {
                    return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
                }
                return route.abort();
            });
            if (mode === 'no-observer') await context.addInitScript(() => { window.IntersectionObserver = undefined; });
            const page = await context.newPage();
            const errors = [];
            page.on('pageerror', e => errors.push(e.message));
            await page.goto(url);
            const blocks = page.locator('.fade-in');
            assert.equal(await blocks.count(), 7);

            if (mode !== 'normal') {
                assert.deepEqual(await blocks.evaluateAll(nodes => nodes.map(n => getComputedStyle(n).opacity)), Array(7).fill('1'));
            } else {
                for (const el of await blocks.all()) {
                    await el.evaluate(node => node.scrollIntoView({ behavior: 'instant', block: 'center' }));
                    await page.waitForFunction(node => node.classList.contains('visible'), await el.elementHandle());
                }
            }

            if (mode !== 'no-js') {
                const lastSection = page.locator('#s5');
                await lastSection.evaluate(node => node.scrollIntoView({ behavior: 'instant', block: 'start' }));
                await page.waitForFunction(() => document.querySelector('.toc-list a[href="#s5"]').classList.contains('active'));
                assert.deepEqual(errors, []);
            }
            await context.close();
        }
    }
    console.log('Why Sanskrit: all seven blocks readable without JS/observer; normal reveal and TOC passed at 320 and 1280px.');
} finally {
    await browser.close();
}
