import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { after, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

// Build the repository assets first. VITE_BUILD_DIR can point to an isolated build.
const root = new URL('../../', import.meta.url);
const build = resolve(process.env.VITE_BUILD_DIR ?? fileURLToPath(new URL('public/build', root)));
const manifest = JSON.parse(await readFile(resolve(build, 'manifest.json'), 'utf8'));
const css = await readFile(resolve(build, manifest['resources/css/app.css'].file));
const blade = await readFile(new URL('resources/views/survey/form.blade.php', root), 'utf8');
const scale = blade.split("@elseif($question['type'] === 'scale')")[1]?.split("@elseif($question['type'] === 'textarea')")[0];
const classes = scale?.match(/<input type="radio"[^>]* class="([^"]*)"[^>]*><span class="([^"]+)"/);
assert.ok(classes, 'The regression must use the actual scale input and label classes.');

const boxes = [1, 2, 3, 4, 5].map(value =>
    `<label class="cursor-pointer"><input type="radio" name="scale" value="${value}" class="${classes[1]}"><span class="${classes[2]}">${value}</span></label>`
).join('');
const markup = `<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="/app.css">
<form class="bg-[#111622] p-6"><input aria-label="Перед шкалой">
<div class="flex flex-wrap gap-2">${boxes}</div><input aria-label="После шкалы"></form>`;

const origin = 'http://survey-scale-fixture.test';
const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
after(() => browser.close());

for (const width of [320, 1280]) {
    for (const javaScriptEnabled of [true, false]) {
        test(`${width}px, JS ${javaScriptEnabled}: Tab shows focus on the visible scale number`, async () => {
            const context = await browser.newContext({
                viewport: { width, height: 800 }, javaScriptEnabled, serviceWorkers: 'block',
            });
            try {
                await context.route('**/*', route => {
                    const url = new URL(route.request().url());
                    if (url.origin !== origin || route.request().method() !== 'GET') return route.abort();
                    if (url.pathname === '/') return route.fulfill({ contentType: 'text/html; charset=utf-8', body: markup });
                    if (url.pathname === '/app.css') return route.fulfill({ contentType: 'text/css', body: css });
                    return route.abort();
                });
                const page = await context.newPage();
                await page.goto(origin);
                const radios = page.getByRole('radio');
                const first = page.getByRole('radio', { name: '1', exact: true });
                const number = first.locator('xpath=..').locator(':scope > span');
                const outline = () => number.evaluate(node => {
                    const css = getComputedStyle(node);
                    return [css.outlineStyle, css.outlineWidth, css.outlineOffset];
                });
                assert.deepEqual(await radios.evaluateAll(elements => elements.map(el => el.value)), ['1', '2', '3', '4', '5']);
                assert.equal((await outline())[0], 'none');

                await page.getByRole('textbox', { name: 'Перед шкалой' }).focus();
                await page.keyboard.press('Tab');
                assert.ok(await first.evaluate(el => el === document.activeElement && el.matches(':focus-visible')));
                assert.deepEqual(await outline(), ['solid', '2px', '2px'], 'The visible scale number must show a focus outline.');

                await page.keyboard.press('Tab');
                assert.ok(await page.getByRole('textbox', { name: 'После шкалы' }).evaluate(el => el === document.activeElement));
                assert.equal((await outline())[0], 'none');
                assert.equal(await page.locator('input[name="scale"]:checked').count(), 0);
            } finally {
                await context.close();
            }
        });
    }
}
