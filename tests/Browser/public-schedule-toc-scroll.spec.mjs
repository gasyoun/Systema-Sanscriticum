import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const blade = readFileSync(new URL('../../resources/views/schedule/page.blade.php', import.meta.url), 'utf8');
const css = blade.match(/<style>([\s\S]*?)<\/style>/)?.[1];
assert.ok(css, 'Expected the public timetable styles in the route template');

const browser = await chromium.launch({
    executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined,
});
after(() => browser.close());

for (const [width, height, stickyHeight] of [[390, 844, 65], [1280, 800, 89]]) {
    test(`native timetable outline link lands below the sticky header at ${width}px`, async () => {
        const page = await browser.newPage({ viewport: { width, height }, serviceWorkers: 'block' });
        try {
            await page.route('**/*', route => route.abort());
            // Use the timetable's real styles, but no real course data or network.
            // Header heights are from the mobile and desktop shop layout.
            await page.setContent(`<!doctype html><meta charset="utf-8"><style>
                ${css}
                body { margin: 0; }
                header { position: sticky; top: 0; z-index: 40; height: ${stickyHeight}px; background: white; }
                .fixture-spacer { height: 900px; }
            </style>
            <header>Магазин</header>
            <nav aria-label="Оглавление расписания">
                <a class="sch-toc-link" href="#sch-1">Первый синтетический курс</a>
            </nav>
            <div class="fixture-spacer"></div>
            <details class="sch-acc" id="sch-1">
                <summary class="sch-sum"><span class="sch-title">Первый синтетический курс</span></summary>
                <p>Пробное занятие</p>
            </details>
            <div class="fixture-spacer"></div>`);

            await page.keyboard.press('Tab');
            assert.equal(await page.evaluate(() => document.activeElement.matches('.sch-toc-link')), true);
            await page.keyboard.press('Enter');
            await page.waitForFunction(() => {
                const card = document.querySelector('#sch-1');
                const margin = parseFloat(getComputedStyle(card).scrollMarginTop);
                return location.hash === '#sch-1' && Math.abs(card.getBoundingClientRect().top - margin) < 2;
            });

            const geometry = await page.evaluate(() => ({
                headerBottom: document.querySelector('header').getBoundingClientRect().bottom,
                cardTop: document.querySelector('#sch-1').getBoundingClientRect().top,
                open: document.querySelector('#sch-1').open,
            }));
            assert.ok(geometry.cardTop >= geometry.headerBottom,
                `sticky header overlaps the timetable target: ${JSON.stringify(geometry)}`);
            assert.equal(geometry.open, false, 'native accordion behaviour must not change');
        } finally {
            await page.close();
        }
    });
}
