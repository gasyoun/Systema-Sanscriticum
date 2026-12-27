// Export the real GET /dvaram/help response from a local Laravel feature test
// acting as a synthetic student (withVite). Run with that HTML and its Vite build:
// CABINET_GUIDE_HTML=/tmp/guide.html CABINET_GUIDE_BUILD_DIR=/tmp/public/build \
//   node --test tests/Browser/cabinet-guide-table-reflow.spec.mjs
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { resolve, sep } from 'node:path';
import test from 'node:test';
import { chromium } from 'playwright';

const origin = 'http://localhost';
const guideUrl = origin + '/dvaram/help';

test('the in-cabinet guide keeps its whole help table readable after keyboard navigation', async t => {
    assert.ok(process.env.CABINET_GUIDE_HTML, 'Supply a synthetic GET /dvaram/help HTML export');
    const html = await readFile(process.env.CABINET_GUIDE_HTML, 'utf8');
    const build = resolve(process.env.CABINET_GUIDE_BUILD_DIR || 'public/build');
    const livewire = resolve('vendor/livewire/livewire/dist/livewire.min.js');
    const browser = await chromium.launch({
        executablePath: process.env.CHROMIUM_BIN,
        args: ['--disable-background-networking', '--blink-settings=imagesEnabled=false'],
    });

    try {
        for (const width of [320, 390, 1280]) {
            for (const javaScriptEnabled of [false, true]) {
                await t.test(width + 'px, JS ' + (javaScriptEnabled ? 'on' : 'off'), async scenario => {
                    const page = await browser.newPage({
                        viewport: { width, height: 800 }, javaScriptEnabled, serviceWorkers: 'block', reducedMotion: 'reduce',
                        storageState: { cookies: [], origins: [{ origin, localStorage: [
                            { name: 'cookie_consent_v2', value: '{"analytics":false,"v":2}' },
                        ] }] },
                    });
                    try {
                        await page.route('**/*', async route => {
                            const request = route.request();
                            const url = new URL(request.url());
                            if (url.origin !== origin || request.method() !== 'GET' || request.resourceType() === 'media') {
                                return route.abort();
                            }
                            if (url.href === guideUrl) {
                                return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
                            }
                            if (url.pathname === '/livewire/livewire.min.js') {
                                return route.fulfill({ path: livewire, contentType: 'text/javascript' });
                            }
                            if (url.pathname.startsWith('/build/')) {
                                const asset = resolve(build, url.pathname.slice('/build/'.length));
                                if (asset.startsWith(build + sep)) return route.fulfill({ path: asset });
                            }
                            return route.abort();
                        });
                        const response = await page.goto(guideUrl);
                        assert.equal(response?.status(), 200);
                        if (javaScriptEnabled) await page.waitForFunction(() => window.Alpine !== undefined);
                        await page.evaluate(() => document.fonts.ready);

                        const article = page.getByRole('main').locator('article.student-guide');
                        const chapter = article.getByRole('link', { name: /Подпись в Zoom: что засчитается/ });
                        const href = await chapter.getAttribute('href');
                        assert.ok(href?.startsWith('#'));
                        for (let i = 0; i < 80 && !await chapter.evaluate(a => a === document.activeElement); i++) {
                            await page.keyboard.press('Tab');
                        }
                        assert.ok(await chapter.evaluate(a => a === document.activeElement));
                        await page.keyboard.press('Shift+Tab');
                        assert.ok(!await chapter.evaluate(a => a === document.activeElement));
                        await page.keyboard.press('Tab');
                        assert.ok(await chapter.evaluate(a => a === document.activeElement));
                        await page.keyboard.press('Enter');
                        await page.waitForFunction(link => decodeURIComponent(location.hash) === decodeURIComponent(link), href);
                        assert.equal(await article.locator(':target').count(), 1);

                        const table = article.getByRole('table');
                        assert.equal(await table.getByRole('columnheader').count(), 3);
                        assert.ok(await table.getByRole('cell').count() > 0);
                        const metrics = await table.evaluate(element => {
                            const articleBox = element.closest('article').getBoundingClientRect();
                            const width = document.documentElement.clientWidth;
                            const tableBox = element.getBoundingClientRect();
                            const outside = Math.max(0, tableBox.right - Math.min(articleBox.right, width));
                            let clippedCells = 0;
                            for (const cell of element.querySelectorAll('th,td')) {
                                const walker = document.createTreeWalker(cell, NodeFilter.SHOW_TEXT);
                                const box = cell.getBoundingClientRect();
                                let clipped = false;
                                while (walker.nextNode()) {
                                    if (!walker.currentNode.textContent.trim()) continue;
                                    const range = document.createRange();
                                    range.selectNodeContents(walker.currentNode);
                                    for (const line of range.getClientRects()) {
                                        if (line.right > Math.min(box.right, width) + 1 || line.left < Math.max(box.left, 0) - 1) {
                                            clipped = true;
                                        }
                                    }
                                }
                                if (clipped) clippedCells++;
                            }
                            return { width, outside: Math.round(outside), clippedCells };
                        });
                        scenario.diagnostic(JSON.stringify(metrics));
                        assert.equal(metrics.width, width);
                        assert.ok(metrics.outside <= 1, 'Table is wider than its readable area');
                        assert.equal(metrics.clippedCells, 0, 'Every line of every cell should fit');
                    } finally {
                        await page.close();
                    }
                });
            }
        }
    } finally {
        await browser.close();
    }
});
