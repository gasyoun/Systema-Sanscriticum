import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { chromium } from 'playwright';

const url = 'http://life-rules.test/promo';
const source = await readFile(new URL('../../resources/views/promo/blocks/life_rules_block.blade.php', import.meta.url), 'utf8');
const section = source.match(/<section\b[^>]*x-data="\{ expanded: false \}"[^>]*>/)?.[0];
const item = source.match(/<li\b[\s\S]*?<\/li>/)?.[0];
const control = source.match(/<div class="relative mt-6 text-center"[^>]*>[\s\S]*?<\/div>/)?.[0];
const style = source.match(/<style>[\s\S]*?<\/style>/)?.[0];
assert.ok(section && item && control && style, 'The fixture uses the real manifesto markup, Alpine state and hiding rule');
const alpine = await readFile(new URL('../../node_modules/alpinejs/dist/cdn.min.js', import.meta.url));

const ruleText = i => 'Синтетическое правило ' + (i + 1) + '.';
function fixture(count) {
    const rules = Array.from({ length: count }, (_, i) =>
        item.replace(/@if\(\$index >= \$collapsedCount\)(.*?)@endif/, i >= 2 ? '$1' : '')
            .replace('{{ $index + 1 }}', i + 1)
            .replace("{{ $item['text'] }}", ruleText(i))).join('');
    return '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        + style + '<script defer src="/alpine.js"></script>' + section + '<ol>' + rules + '</ol>'
        + (count > 2 ? control.replace('{{ $items->count() }}', count) : '') + '</section>';
}

test('published manifesto rules remain readable when Alpine does not start', async t => {
    const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined });

    try {
        for (const width of [320, 1280]) {
            for (const [mode, count] of [['no-js', 5], ['blocked', 5], ['alpine', 5], ['alpine', 2]]) {
                await t.test(width + 'px, ' + mode + ', ' + count + ' rules', async () => {
                    const page = await browser.newPage({ viewport: { width, height: 800 }, javaScriptEnabled: mode !== 'no-js', serviceWorkers: 'block' });

                    try {
                        await page.route('**/*', route => {
                            const request = route.request();
                            if (request.method() !== 'GET') return route.abort();
                            if (request.url() === url) return route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture(count) });
                            if (mode === 'alpine' && request.url() === new URL('/alpine.js', url).href) {
                                return route.fulfill({ contentType: 'application/javascript', body: alpine });
                            }
                            return route.abort();
                        });
                        assert.equal((await page.goto(url)).status(), 200);
                        const list = page.locator('ol > li');
                        const buttons = page.getByRole('button');
                        assert.deepEqual((await list.locator('p').allTextContents()).map(text => text.trim()),
                            Array.from({ length: count }, (_, i) => ruleText(i)));
                        const visibleRules = list.filter({ visible: true });

                        if (mode !== 'alpine') {
                            assert.equal(await visibleRules.count(), count, 'All public rules must be readable without Alpine');
                            assert.equal(await buttons.count(), 0, 'No inert disclosure control in the fallback');
                            return;
                        }

                        await page.waitForFunction(() => !!window.Alpine);
                        assert.equal(await visibleRules.count(), 2);
                        if (count === 2) {
                            assert.equal(await buttons.count(), 0);
                            return;
                        }

                        await page.keyboard.press('Tab');
                        const expand = page.getByRole('button', { name: 'Показать все 5 правил' });
                        assert.equal(await expand.evaluate(el => el === document.activeElement), true);
                        await page.keyboard.press('Space');
                        await list.last().waitFor({ state: 'visible' });
                        assert.equal(await visibleRules.count(), 5);
                        const collapse = page.getByRole('button', { name: 'Свернуть' });
                        assert.equal(await collapse.evaluate(el => el === document.activeElement), true);
                        await page.keyboard.press('Space');
                        await list.last().waitFor({ state: 'hidden' });
                        assert.equal(await visibleRules.count(), 2);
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
