import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import test from 'node:test';
import { chromium } from 'playwright';

// Offline native-keyboard test with production button classes and compiled Vite CSS.
// npm run build && node --test tests/Browser/cabinet-message-button-focus.spec.mjs
const template = await readFile(new URL('../../resources/views/student/messages.blade.php', import.meta.url), 'utf8');
const parts = [...template.matchAll(/<button @click="markRead\(id\); expanded = !expanded"\s+class="([^"]+)"\s*>/g)];
assert.equal(parts.length, 1, 'Expected one message header button template');
const [, buttonClass] = parts[0];

const build = resolve(process.env.VITE_BUILD_DIR ?? 'public/build');
const manifest = JSON.parse(await readFile(resolve(build, 'manifest.json'), 'utf8'));
const css = await readFile(resolve(build, manifest['resources/css/app.css'].file), 'utf8');
const html = '<!doctype html><html lang="ru"><meta charset="utf-8"><style>' + css + '</style>' +
    '<body class="font-nunito"><main class="m-4 max-w-3xl overflow-hidden rounded-[2rem] bg-[#FFF9F5]">' +
    ['Первое сообщение','Второе сообщение'].map(label => '<button type="button" class="' + buttonClass +
        '">' + label + '</button>').join('') + '</main></body></html>';

test('message list shows an inset keyboard focus indicator without opening a message', async (t) => {
    const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
    try {
        for (const width of [320, 1280]) {
            for (const javaScriptEnabled of [false, true]) {
                await t.test(width + 'px, JavaScript ' + (javaScriptEnabled ? 'on' : 'off'), async () => {
                    const context = await browser.newContext({ viewport: { width, height: 800 }, javaScriptEnabled, serviceWorkers: 'block' });
                    try {
                        await context.route('**/*', route => route.abort());
                        const page = await context.newPage();
                        await page.setContent(html);
                        const first = page.getByRole('button', { name: 'Первое сообщение' });
                        const second = page.getByRole('button', { name: 'Второе сообщение' });
                        const originalBounds = await first.boundingBox();

                        const focus = async button => {
                            const actual = await button.evaluate(node => {
                                const css = getComputedStyle(node);
                                return {
                                    isFocused: document.activeElement === node && node.matches(':focus-visible'),
                                    style: css.outlineStyle,
                                    width: parseFloat(css.outlineWidth),
                                    offset: parseFloat(css.outlineOffset),
                                };
                            });
                            assert.ok(actual.isFocused, 'The intended native button receives keyboard focus');
                            assert.equal(actual.style, 'solid', 'The focused message has a visible outline');
                            assert.ok(actual.width >= 2 && actual.offset <= -actual.width, 'The outline is painted inside the clipping container');
                        };

                        await page.keyboard.press('Tab');
                        await focus(first);
                        assert.deepEqual(await first.boundingBox(), originalBounds);
                        await page.keyboard.press('Tab');
                        await focus(second);
                        await page.keyboard.press('Shift+Tab');
                        await focus(first);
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
