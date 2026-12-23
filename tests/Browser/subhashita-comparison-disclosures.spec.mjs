// node --test tests/Browser/subhashita-comparison-disclosures.spec.mjs
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { chromium } from 'playwright';

const url = 'http://fixture.invalid/subhashita-audio-compare.html';

function buildFixture() {
    const dir = mkdtempSync(join(tmpdir(), 'subhashita-disclosures-'));
    const path = name => join(dir, name);
    const relevant = { first: 1, second: 2, last: 301 };
    const texts = Array.from({ length: 301 }, (_, index) => {
        const num = index + 1;
        return { num, deva: 'वाक्यम्', iast: 'fixture-saying-' + num };
    });
    try {
        writeFileSync(path('deck.json'), '{"cards":[]}');
        writeFileSync(path('matches.json'), JSON.stringify(Object.fromEntries(
            Object.entries(relevant).map(([id, is_num]) => [id, { tier: 'EXACT', is_num }]),
        )));
        writeFileSync(path('sentences.json'), JSON.stringify(Object.keys(relevant).map(
            id => ({ id, book: 'Синтетический учебник', lesson: 1, text: id + ' fixture passage' }),
        )));
        writeFileSync(path('sayings.jsonl'), texts.map(text => JSON.stringify(text)).join('\n') + '\n');

        const script = fileURLToPath(new URL('../../scripts/build_subhashita_audio_page.py', import.meta.url));
        const build = spawnSync(process.env.PYTHON || 'python3', [
            script, '--deck', path('deck.json'), '--matches', path('matches.json'),
            '--sentences', path('sentences.json'), '--sprueche', path('sayings.jsonl'),
            '--out', path('compare.html'),
        ], { encoding: 'utf8' });
        assert.ifError(build.error);
        assert.equal(build.status, 0, build.stderr);
        assert.match(build.stdout, /sayings=301 with_ours=3 audio=0 textbook_quotes=3 non_boet=0/);
        return readFileSync(path('compare.html'), 'utf8');
    } finally { rmSync(dir, { recursive: true, force: true }); }
}

async function visit(browser, html, viewport, verify) {
    const context = await browser.newContext({ viewport, serviceWorkers: 'block' });
    try {
        const rejected = [];
        await context.route('**/*', route => {
            const request = route.request();
            if (request.method() === 'GET' && request.url() === url) {
                return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
            }
            if (request.method() === 'GET' && request.url() === new URL('/favicon.ico', url).href) {
                return route.fulfill({ status: 204 });
            }
            rejected.push(request.method() + ' ' + request.url());
            return route.abort();
        });

        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        assert.equal((await page.goto(url)).status(), 200);
        assert.equal(await page.locator('audio').count(), 0);
        await verify(page);
        assert.deepEqual(errors, []);
        assert.deepEqual(rejected, []);
    } finally { await context.close(); }
}

function openRows(page) {
    return page.locator('#list .row.open').evaluateAll(rows => rows.map(row => Number(row.dataset.num)));
}

test('the generated comparison page keeps row buttons and bulk disclosure in sync', async t => {
    const html = buildFixture();
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH || undefined });
    try {
        for (const width of [390, 1280]) {
            await t.test(`mixed → open all → close all with keyboard at ${width}px`, async () => {
                await visit(browser, html, { width, height: 800 }, async page => {
                    const bulk = page.locator('#all');
                    const first = page.locator('[data-num="1"] .rowbtn');
                    const second = page.locator('[data-num="2"] .rowbtn');
                    await first.press('Enter');
                    assert.deepEqual(await openRows(page), [1]);

                    assert.equal(await bulk.textContent(), 'раскрыть все (на странице)');
                    await bulk.press('Enter');
                    assert.deepEqual(await openRows(page), [1, 2], 'bulk expand must not close a mixed selection');
                    assert.equal(await bulk.textContent(), 'свернуть все (на странице)');
                    for (const button of [first, second]) {
                        assert.equal(await button.getAttribute('aria-expanded'), 'true');
                        assert.equal(await button.textContent(), 'наше ▴');
                    }

                    await bulk.press('Enter');
                    assert.deepEqual(await openRows(page), []);
                    assert.equal(await bulk.textContent(), 'раскрыть все (на странице)');
                    for (const button of [first, second]) {
                        assert.equal(await button.getAttribute('aria-expanded'), 'false');
                        assert.equal(await button.textContent(), 'наше ▸');
                    }
                    assert.equal(await bulk.evaluate(el => document.activeElement === el), true);
                });
            });
        }

        await t.test('loading more and filtering update the bulk action for currently shown material', async () => {
            await visit(browser, html, { width: 390, height: 800 }, async page => {
                const bulk = page.locator('#all');
                await bulk.press('Enter');
                assert.deepEqual(await openRows(page), [1, 2], 'rows without material must never open');
                await page.getByRole('button', { name: 'показать ещё', exact: true }).press('Enter');
                assert.equal(await bulk.textContent(), 'раскрыть все (на странице)');
                await bulk.press('Enter');
                assert.deepEqual(await openRows(page), [1, 2, 301]);

                await page.locator('#q').fill('fixture-saying-301');
                assert.deepEqual(await openRows(page), []);
                assert.equal(await bulk.isEnabled(), true);
                await bulk.press('Enter');
                assert.deepEqual(await openRows(page), [301]);

                await page.locator('#q').fill('not-in-fixture');
                assert.deepEqual(await openRows(page), []);
                assert.equal(await bulk.isEnabled(), false);
            });
        });
    } finally { await browser.close(); }
});
