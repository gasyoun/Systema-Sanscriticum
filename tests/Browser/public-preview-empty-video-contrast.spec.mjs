// npm run build
// node --test tests/Browser/public-preview-empty-video-contrast.spec.mjs
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { chromium } from 'playwright';

const url = 'http://empty-preview.test/k/synthetic-course/preview';
const template = await readFile(new URL('../../resources/views/shop/preview.blade.php', import.meta.url), 'utf8');
const panel = template.match(/<div class="relative aspect-video w-full bg-black">/)?.[0];
const fallback = template.match(/@elseif\(\$lesson->video_url\)[\s\S]*?@else([\s\S]*?)@endif/)?.[1];
assert.ok(panel && fallback, 'Expected the real empty preview markup and background');
const build = process.env.VITE_BUILD_DIR ?? fileURLToPath(new URL('../../public/build/', import.meta.url));
const manifest = JSON.parse(await readFile(resolve(build, 'manifest.json'), 'utf8'));
const css = await readFile(resolve(build, manifest['resources/css/app.css'].file));
const fixture = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
    + '<link rel="stylesheet" href="/app.css"><main>' + panel + fallback + '</div></main>';

test('the no-video explanation is readable against the actual preview background', async t => {
    const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined });

    try {
        for (const width of [320, 1280]) {
            for (const javaScriptEnabled of [true, false]) {
                await t.test(width + 'px' + (javaScriptEnabled ? '' : ' without JavaScript'), async () => {
                    const page = await browser.newPage({ viewport: { width, height: 800 }, javaScriptEnabled, serviceWorkers: 'block' });

                    try {
                        await page.route('**/*', route => {
                            const request = route.request();
                            if (request.method() !== 'GET') return route.abort();
                            if (request.url() === url) return route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture });
                            if (request.url() === new URL('/app.css', url).href) return route.fulfill({ contentType: 'text/css', body: css });
                            return route.abort();
                        });
                        assert.equal((await page.goto(url)).status(), 200);
                        const message = page.getByText('Видео скоро появится.', { exact: true });
                        assert.equal(await message.isVisible(), true);
                        const ratio = await message.evaluate(el => {
                            // Browser-resolved sRGB handles Tailwind's OKLCH palette.
                            const canvas = document.createElement('canvas');
                            canvas.width = canvas.height = 1;
                            const ctx = canvas.getContext('2d', { colorSpace: 'srgb', willReadFrequently: true });
                            function pixels(style) {
                                ctx.clearRect(0, 0, 1, 1);
                                ctx.fillStyle = style;
                                ctx.fillRect(0, 0, 1, 1);
                                return Array.from(ctx.getImageData(0, 0, 1, 1).data);
                            }
                            function luminance(color) {
                                const rgb = color.slice(0, 3).map(v => v / 255)
                                    .map(v => v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
                                return 0.2126 * rgb[0] + 0.7152 * rgb[1] + 0.0722 * rgb[2];
                            }
                            const text = pixels(getComputedStyle(el).color);
                            const background = pixels(getComputedStyle(el.closest('.aspect-video')).backgroundColor);
                            const [dark, light] = [luminance(text), luminance(background)].sort((a, b) => a - b);
                            return (light + 0.05) / (dark + 0.05);
                        });
                        assert.ok(ratio >= 4.5, 'The placeholder text must meet 4.5:1 contrast; got ' + ratio.toFixed(2));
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
