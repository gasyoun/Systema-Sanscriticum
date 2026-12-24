import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import test from 'node:test';
import { chromium } from 'playwright';

// Offline geometry test: production classes and compiled Vite CSS, no account or review requests.
// npm run build && node --test tests/Browser/cabinet-srs-statistics-reflow.spec.mjs
const template = await readFile(new URL('../../resources/views/student/srs-stats.blade.php', import.meta.url), 'utf8');
const parts = [...template.matchAll(/<li class="([^"]+)">\s*<span class="([^"]+)">[^<]*<\/span>\s*<span class="([^"]+)">[^<]*<\/span>\s*<\/li>/g)];
assert.equal(parts.length, 1, 'Expected one recent-error row template');
const [, rowClass, wordClass, glossClass] = parts[0];

const build = resolve(process.env.VITE_BUILD_DIR ?? 'public/build');
const manifest = JSON.parse(await readFile(resolve(build, 'manifest.json'), 'utf8'));
const css = await readFile(resolve(build, manifest['resources/css/app.css'].file), 'utf8');

const pairs = [
    ['kāvyālaṅkārasūtravṛtti', 'Комментарий к сутрам об украшениях поэзии'],
    ['उत्तररामचरितम्', 'Последнее деяние Рамы'],
    ['śāstrārthaprakaraṇopapattivicāravimarśa', 'Длинный учебный пример'],
    ['śāntiḥ', 'покой'],
];
const html = '<!doctype html><html lang="ru"><meta charset="utf-8"><style>' + css + '</style>' +
    '<body class="font-nunito"><main><ul class="overflow-hidden mx-auto" style="width:min(670px, calc(100vw - 114px))">' +
    pairs.map(([word, gloss]) => '<li class="' + rowClass + '"><span class="' + wordClass + '">' +
        word + '</span><span class="' + glossClass + '">' + gloss + '</span></li>').join('') +
    '</ul></main></body></html>';

test('recent errors keep every Sanskrit word and translation inside its own row', async (t) => {
    const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
    try {
        for (const width of [320, 390, 1280]) {
            for (const javaScriptEnabled of [false, true]) {
                await t.test(width + 'px, JavaScript ' + (javaScriptEnabled ? 'on' : 'off'), async () => {
                    const context = await browser.newContext({ viewport: { width, height: 800 }, javaScriptEnabled, serviceWorkers: 'block' });
                    try {
                        await context.route('**/*', route => route.abort());
                        const page = await context.newPage();
                        await page.setContent(html);
                        const rows = page.getByRole('listitem');
                        assert.equal(await rows.count(), pairs.length);
                        const rendered = await rows.evaluateAll(items => items.map(item => {
                            const row = item.getBoundingClientRect();
                            const children = [...item.children];
                            return {
                                labels: children.map(child => child.textContent),
                                contained: children.map(child => {
                                    const range = document.createRange();
                                    range.selectNodeContents(child);
                                    const boxes = [...range.getClientRects()];
                                    return boxes.length > 0 && boxes.every(box => box.left >= row.left - 1 && box.right <= row.right + 1);
                                }),
                                shareLine: Math.abs(children[0].getBoundingClientRect().top - children[1].getBoundingClientRect().top) < 1,
                            };
                        }));
                        assert.deepEqual(rendered.map(item => item.labels), pairs);
                        assert.ok(rendered[0].contained.every(Boolean), 'The normal IAST/translation pair overflows: ' + JSON.stringify(rendered[0]));
                        assert.ok(rendered.every(item => item.contained.every(Boolean)), JSON.stringify(rendered));
                        assert.equal(rendered.at(-1).shareLine, true, 'A short pair still fits side by side');
                        if (width === 1280) {
                            assert.ok(rendered.every(item => item.shareLine), 'Wide rows stay side by side');
                        }
                    } finally {
                        await context.close();
                    }
                });
            }
        }
    } finally {
        await browser.close();
    }
});
