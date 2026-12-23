// node --test tests/Browser/course-materials-download.spec.mjs (Playwright Chromium).
// Use the real classic course link with a loopback-only ZIP response.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { test } from 'node:test';
import { chromium } from 'playwright';

const blade = readFileSync(new URL('../../resources/views/student/course.blade.php', import.meta.url), 'utf8');
const route = /\{\{\s*route\('student\.course\.materials\.download', \$course->slug\)\s*\}\}/u;
const anchor = blade.match(/<a href="\{\{\s*route\('student\.course\.materials\.download', \$course->slug\)\s*\}\}"[\s\S]*?<\/a>/u)?.[0];
assert.ok(anchor, 'The classic course must still link to its materials archive');
const coursePath = '/c/fixture';
const downloadPath = coursePath + '/materials/download';
const archive = Buffer.from('504b0506000000000000000000000000000000000000', 'hex');

for (const cancel of [false, true]) {
    test('a learner can download again after ' + (cancel ? 'cancelling' : 'finishing'), { timeout: 20000 }, async () => {
        let requests = 0;
        const server = createServer((request, response) => {
            if (request.url === coursePath) {
                response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
                response.end('<!doctype html><style>.pointer-events-none{pointer-events:none}</style>' + anchor.replace(route, downloadPath));
                return;
            }
            if (request.url !== downloadPath) {
                response.writeHead(404).end();
                return;
            }

            requests++;
            response.writeHead(200, {
                'Content-Type': 'application/zip',
                'Content-Disposition': 'attachment; filename="fixture.zip"',
                'Content-Length': archive.length,
                'X-Content-Type-Options': 'nosniff',
            });
            if (cancel && requests === 1) {
                // Leave a real Chromium download in progress until cancelled.
                response.write(archive.subarray(0, 1));
            } else {
                response.end(archive);
            }
        });
        await new Promise((resolve, reject) => server.once('error', reject).listen(0, '127.0.0.1', resolve));
        const origin = 'http://127.0.0.1:' + server.address().port;
        let browser;
        try {
            browser = await chromium.launch();
            const context = await browser.newContext({ acceptDownloads: true, serviceWorkers: 'block' });
            const page = await context.newPage();
            await page.route('**/*', (request) => {
                if (new URL(request.request().url()).origin !== origin) return request.abort();
                return request.continue();
            });
            const courseUrl = origin + coursePath;
            await page.goto(courseUrl);
            const link = page.locator('a[href="' + downloadPath + '"]');
            const download = () => Promise.all([
                page.waitForEvent('download', { timeout: 5000 }),
                link.click({ timeout: 5000 }),
            ]).then(([item]) => item);

            const first = await download();
            assert.equal(first.suggestedFilename(), 'fixture.zip');
            if (cancel) {
                await first.cancel();
                assert.match(await first.failure() ?? '', /cancel/i);
            } else {
                assert.equal(await first.failure(), null);
            }

            assert.equal(page.url(), courseUrl);
            assert.equal(await link.evaluate((element) => getComputedStyle(element).pointerEvents), 'auto');
            assert.equal(await link.innerText(), 'Скачать все материалы');

            const second = await download();
            assert.equal(await second.failure(), null);
            assert.equal(requests, 2);
        } finally {
            await browser?.close();
            server.closeAllConnections();
            await new Promise((resolve) => server.close(resolve));
        }
    });
}
