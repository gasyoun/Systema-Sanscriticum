// Run with: node --test tests/Browser/materials-card-keyboard.spec.mjs
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { chromium } from 'playwright';

const blade = readFileSync(new URL('../../resources/views/shop/materials.blade.php', import.meta.url), 'utf8');
const cover = blade.match(/\{\{-- Обложка[\s\S]*?--\}\}\s*(<a [\s\S]+?>)/u)?.[1];
const title = blade.match(/(<a href="\{\{ \$card\['url'\] \}\}"[^\n]+class="block">)\s*<h2/u)?.[1];
const actions = blade.slice(blade.indexOf('{{-- Воронка:')).match(/<a [\s\S]+?>/gu);
assert.ok(cover && title && actions?.length >= 2, 'The materials card links are missing');

const cards = [
    { title: 'Как читать деванагари', url: '/s/text', next: '/online', open: 'Читать', external: false },
    { title: 'Беседа о санскрите', url: 'https://videos.test/lesson', next: '/online/s-chego-nachat', open: 'Смотреть', external: true },
];
const origin = 'https://route.test';
const entry = '/online/materialy';

function anchor(markup, card, key, text) {
    return markup
        .replace("{{ $card['url'] }}", card.url)
        .replace("{{ $card['cta']['url'] }}", card.next)
        .replaceAll("{{ $card['title'] }}", card.title)
        .replaceAll('{{ $openLabel }}', card.open)
        .replace(/@if\(\$card\['external'\]\) ([^\n]+) @endif/u, (_, attrs) => card.external ? attrs : '')
        .replace(/>$/u, ' data-fixture="' + key + '">') + text + '</a>';
}

const html = '<!doctype html><meta charset="utf-8">' + cards.map(card =>
    '<article>' + anchor(cover, card, 'cover', 'Материал') +
    anchor(title, card, 'title', '<h2>' + card.title + '</h2>') +
    anchor(actions[0], card, 'action', card.open + ' →') +
    anchor(actions[1], card, 'next', 'Дальше') + '</article>',
).join('');

async function useMaterials(check) {
    const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
    try {
        const context = await browser.newContext({ serviceWorkers: 'block' });
        const page = await context.newPage();
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin !== origin || route.request().method() !== 'GET') return route.abort();
            if (url.pathname === entry) return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
            if (url.pathname === '/s/text') return route.fulfill({ contentType: 'text/html; charset=utf-8', body: '<h1>' + cards[0].title + '</h1>' });
            return route.abort();
        });

        await page.goto(origin + entry);
        await check(page);
    } finally {
        await browser.close();
    }
}

test('each distinct card destination has one keyboard stop and Enter opens the named material', { timeout: 12000 }, async () => {
    await useMaterials(async page => {
        for (const card of cards) {
            for (const [key, href] of [['title', card.url], ['next', card.next]]) {
                await page.keyboard.press('Tab');
                const focused = await page.evaluate(() => {
                    const el = document.activeElement;
                    return [el.dataset.fixture, el.getAttribute('href'), el.matches(':focus-visible')];
                });
                assert.deepEqual(focused, [key, href, true]);
            }
        }

        for (let i = 0; i < 3; i++) await page.keyboard.press('Shift+Tab');
        assert.equal(await page.evaluate(() => document.activeElement.textContent.trim()), cards[0].title);
        await page.keyboard.press('Enter');
        await page.waitForURL(origin + cards[0].url);
        await page.getByRole('heading', { name: cards[0].title }).waitFor({ state: 'visible', timeout: 2500 });
    });
});

test('the cover and action remain mouse links, and external media keep their link attributes', { timeout: 12000 }, async () => {
    await useMaterials(async page => {
        const video = page.locator('article').nth(1);
        for (const key of ['cover', 'title', 'action']) {
            const link = video.locator('[data-fixture="' + key + '"]');
            assert.equal(await link.getAttribute('href'), cards[1].url);
            assert.equal(await link.getAttribute('target'), '_blank');
            assert.equal(await link.getAttribute('rel'), 'noopener noreferrer');
        }
        for (const key of ['cover', 'action']) {
            await page.locator('article').first().locator('[data-fixture="' + key + '"]').click();
            await page.waitForURL(origin + cards[0].url);
            await page.getByRole('heading', { name: cards[0].title }).waitFor({ state: 'visible', timeout: 2500 });
            await page.goto(origin + entry);
        }
    });
});
