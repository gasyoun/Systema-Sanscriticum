import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import test from 'node:test';
import { chromium } from 'playwright';

// Offline geometric regression using the real Blade classes and compiled Vite CSS.
// npm run build && node --test tests/Browser/cabinet-course-reading-title-reflow.spec.mjs
const template = await readFile(new URL('../../resources/views/student/reading-course-index.blade.php', import.meta.url), 'utf8');
const parts = [...template.matchAll(/<a href="\{\{\s*route\('student\.reading\.course\.pack',[^\n]+?\}\}"[\s\S]*?<\/a>/g)];
assert.equal(parts.length, 1, 'Expected one course-reading card template');
const classes = [...parts[0][0].matchAll(/class="([^"]+)"/g)].map(part => part[1]);
assert.equal(classes.length, 4);
const [cardClass, titleClass, ordinalClass, statsClass] = classes;

const build = resolve(process.env.VITE_BUILD_DIR ?? 'public/build');
const manifest = JSON.parse(await readFile(resolve(build, 'manifest.json'), 'utf8'));
const css = await readFile(resolve(build, manifest['resources/css/app.css'].file), 'utf8');

const packs = [
    ['Kāvyālaṅkārasūtravṛtti', '112 предл. · 357 слов'],
    ['Abhijñānaśākuntalam', '23 предл. · 405 слов'],
    ['Нала', '20 предл. · 200 слов'],
];
const html = '<!doctype html><html lang="ru"><meta charset="utf-8"><style>' + css + '</style>' +
    '<body class="font-nunito"><main class="mx-auto overflow-hidden" style="width:min(672px, calc(100vw - 32px))">' +
    '<ul class="space-y-3">' + packs.map(([title, stats], i) => '<li><a href="#pack-' + i + '" class="' + cardClass +
        '"><span class="' + titleClass + '"><span class="' + ordinalClass + '">' + (i + 1) + '.</span> ' +
        title + '</span><span class="' + statsClass + '">' + stats + '</span></a></li>').join('') +
    '</ul></main></body></html>';

test('course reading cards keep long titles and stats within the clickable area', async (t) => {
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
                        const cards = page.getByRole('link');
                        assert.equal(await cards.count(), packs.length);
                        const rendered = await cards.evaluateAll(items => items.map(item => {
                            const card = item.getBoundingClientRect();
                            const children = [...item.children];
                            return {
                                labels: children.map(child => child.textContent.trim()),
                                contained: children.map(child => {
                                    const range = document.createRange();
                                    range.selectNodeContents(child);
                                    const boxes = [...range.getClientRects()];
                                    return boxes.length > 0 && boxes.every(box => box.left >= card.left - 1 && box.right <= card.right + 1);
                                }),
                                shareLine: Math.abs(children[0].getBoundingClientRect().top - children[1].getBoundingClientRect().top) < 6,
                            };
                        }));
                        assert.deepEqual(rendered.map(item => item.labels), packs.map(([title, stats], i) => [(i + 1) + '. ' + title, stats]));
                        assert.ok(rendered[0].contained.every(Boolean), 'The long IAST title drives the stats outside its card');
                        assert.ok(rendered.every(item => item.contained.every(Boolean)), JSON.stringify(rendered));
                        assert.ok(rendered.at(-1).shareLine, 'Short cards still keep their title and stats side by side');
                        if (width === 1280) {
                            assert.ok(rendered.every(item => item.shareLine), 'Wide cards stay side by side');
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
