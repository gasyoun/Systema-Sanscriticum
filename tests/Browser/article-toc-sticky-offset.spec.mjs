import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { setTimeout as delay } from 'node:timers/promises';
import { chromium } from 'playwright';

const url = 'http://article-anchor.test/s/synthetic-article';
const stylesheet = await readFile(new URL('../../resources/css/article.css', import.meta.url), 'utf8');
const css = stylesheet.replace(/^@import[^;]+;\s*$/gm, '');
const blade = await readFile(new URL('../../resources/views/articles/show.blade.php', import.meta.url), 'utf8');
const script = blade.match(/@push\('scripts'\)\s*<script>([\s\S]*?)<\/script>/)?.[1];
assert.ok(script, 'The fixture exercises the live article outline script');

function fixture(headerHeight) {
    const body = '<p>Синтетический абзац для проверки прокрутки к разделу статьи.</p>'.repeat(24);

    return '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        + '<style>' + css + 'body{margin:0} header{position:sticky;top:0;z-index:40;background:white;height:'
        + headerHeight + 'px}</style>'
        + '<div class="article-page"><header>Блог</header><div class="article-layout"><main class="article-body">'
        + '<section class="article-section" id="first-section"><h2 class="section-title" id="first-heading">Первый раздел</h2>'
        + '<div class="prose">' + body + '</div></section>'
        + '<section class="article-section" id="second-section"><h2 class="section-title">Второй раздел</h2>'
        + '<div class="prose">' + body + '</div></section>'
        + '<section class="article-section" id="third-section"><h2 class="section-title" id="authored-heading">Третий раздел</h2>'
        + '<div class="prose">' + body + '</div></section></main>'
        + '<aside class="article-sidebar" id="articleSidebar"><ul class="toc-list" id="tocList"></ul></aside>'
        + '</div></div><script>' + script + '</script>';
}

test('article heading fragments land below the sticky header without changing outline links', async t => {
    const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined });
    const cases = [
        { width: 1280, headerHeight: 89, id: 's2', keyboard: true, javaScriptEnabled: true },
        { width: 390, headerHeight: 65, id: 'authored-heading', javaScriptEnabled: true },
        { width: 320, headerHeight: 65, id: 'authored-heading', javaScriptEnabled: false },
        { width: 1280, headerHeight: 89, id: 'second-section', javaScriptEnabled: true },
    ];

    try {
        for (const { width, headerHeight, id, keyboard, javaScriptEnabled } of cases) {
            await t.test(width + 'px #' + id + (javaScriptEnabled ? '' : ' without JavaScript'), async () => {
                const page = await browser.newPage({ viewport: { width, height: 800 }, javaScriptEnabled, serviceWorkers: 'block' });

                try {
                    await page.route('**/*', route => route.request().method() === 'GET' && route.request().url() === url
                        ? route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture(headerHeight) })
                        : route.abort());
                    const targetUrl = url + '#' + id;
                    assert.equal((await page.goto(keyboard ? url : targetUrl)).status(), 200);
                    if (keyboard) {
                        const links = page.locator('#tocList a');
                        assert.deepEqual(await links.evaluateAll(nodes => nodes.map(node => node.getAttribute('href'))),
                            ['#first-heading', '#s2', '#authored-heading']);
                        await page.keyboard.press('Tab');
                        await page.keyboard.press('Tab');
                        assert.equal(await page.locator(':focus').getAttribute('href'), '#s2');
                        await page.keyboard.press('Enter');
                        await page.waitForURL(targetUrl);
                    }
                    assert.equal(page.url(), targetUrl);
                    // Chromium can finish native fragment scrolling shortly after navigation,
                    // including in the case where the document runs no JavaScript.
                    for (let attempt = 0; attempt < 30 && await page.evaluate(() => window.scrollY < 40); attempt++) {
                        await delay(50);
                    }
                    const geometry = await page.locator('#' + id).evaluate(target => ({
                        targetTop: target.getBoundingClientRect().top,
                        headerBottom: document.querySelector('header').getBoundingClientRect().bottom,
                        scrollY: window.scrollY,
                    }));
                    assert.ok(geometry.scrollY > 40, 'The browser performs a native fragment scroll');
                    assert.ok(geometry.targetTop >= geometry.headerBottom - 1 && geometry.targetTop < 800,
                        'The target is not obscured by the sticky header: ' + JSON.stringify(geometry));
                    if (id === 'second-section') assert.ok(Math.abs(geometry.targetTop - 100) < 2);
                } finally {
                    await page.close();
                }
            });
        }
    } finally {
        await browser.close();
    }
});
