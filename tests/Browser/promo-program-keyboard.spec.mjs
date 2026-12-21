// Run against a local Laravel guest landing containing the synthetic program blocks.
// Build assets with npm run build first.
import assert from 'node:assert/strict';
import test from 'node:test';
import { chromium } from 'playwright';

const base = new URL(process.env.BASE_URL ?? 'http://127.0.0.1:8000');
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Use a local Laravel server');
const path = '/synthetic-promo-program-fixture';

async function focusStyle(button) {
    return button.evaluate(async element => {
        // Wait for the existing color transition so contrast is not sampled mid-fade.
        void getComputedStyle(element).outlineColor;
        await Promise.allSettled(element.getAnimations().map(animation => animation.finished));
        const styles = getComputedStyle(element);
        const context = document.createElement('canvas').getContext('2d');
        const rgb = () => [...context.getImageData(0, 0, 1, 1).data.slice(0, 3)];
        const paint = color => {
            context.fillStyle = color;
            context.fillRect(0, 0, 1, 1);
        };
        const luminance = channels => channels
            .map(value => value / 255)
            .map(value => value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4)
            .reduce((sum, value, index) => sum + value * [0.2126, 0.7152, 0.0722][index], 0);
        const ratio = (a, b) => (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
        paint(getComputedStyle(element.parentElement).backgroundColor);
        paint(styles.backgroundColor);
        const background = luminance(rgb());
        paint(styles.outlineColor);
        const outlineRgb = rgb();
        const outline = luminance(outlineRgb);
        const box = element.getBoundingClientRect();
        return {
            outlineStyle: styles.outlineStyle,
            outlineWidth: parseFloat(styles.outlineWidth),
            outlineOffset: parseFloat(styles.outlineOffset),
            contrast: ratio(background, outline),
            outlineRgb,
            width: box.width,
            height: box.height,
        };
    });
}

async function tabTo(page, control) {
    for (let i = 0; i < 40 && !await control.evaluate(el => el === document.activeElement); i++) {
        await page.keyboard.press('Tab');
    }
    assert.equal(await control.evaluate(el => el === document.activeElement), true);
    assert.equal(await control.evaluate(el => el.matches(':focus-visible')), true);
}

function checkRing(metrics) {
    assert.equal(metrics.outlineStyle, 'solid');
    assert.ok(metrics.outlineWidth >= 2 && metrics.outlineOffset <= -metrics.outlineWidth,
        'The focus outline must stay inside the rounded, overflow-hidden module');
    assert.ok(metrics.contrast >= 3, 'Focus outline must contrast with the button');
}

test('public program disclosures have a visible keyboard focus and announce their state', async t => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });
    try {
        for (const [width, colorScheme] of [[320, 'light'], [390, 'light'], [1280, 'light'], [390, 'dark']]) {
            await t.test(width + 'px ' + colorScheme, async scenario => {
                const page = await browser.newPage({ viewport: { width, height: 900 }, colorScheme, serviceWorkers: 'block' });
                try {
                    await page.route('**/*', route => {
                        const request = route.request();
                        const url = new URL(request.url());
                        return request.method() === 'GET' && url.origin === base.origin &&
                            (url.pathname === path || /^\/(?:build\/|fonts\/|images\/|favicon\.ico$)/.test(url.pathname))
                            ? route.continue()
                            : route.abort();
                    });
                    const response = await page.goto(new URL(path, base).href, { waitUntil: 'domcontentloaded' });
                    assert.equal(response?.status(), 200);
                    await page.waitForFunction(() => window.Alpine?.version);
                    await page.evaluate(() => document.fonts.ready);

                    const first = page.getByRole('button', { name: /Читаем слово/ });
                    const second = page.getByRole('button', { name: /Разбираем фразу/ });
                    const fourth = page.getByRole('button', { name: /Сравниваем формы/ });
                    const firstContent = page.getByText('Первая учебная тема: nāma.');
                    const secondContent = page.getByText('Вторая учебная тема: rāmo gacchati.');
                    const fourthContent = page.getByText('Четвёртая учебная тема: vane.');
                    await firstContent.waitFor({ state: 'visible' });
                    await secondContent.waitFor({ state: 'hidden' });
                    const firstNormal = await focusStyle(first);
                    const initial = [await first.getAttribute('aria-expanded'), await second.getAttribute('aria-expanded')];

                    await tabTo(page, first);
                    const firstFocus = await focusStyle(first);
                    assert.equal(firstFocus.width, firstNormal.width);
                    assert.equal(firstFocus.height, firstNormal.height);
                    await page.keyboard.press('Tab');
                    assert.equal(await second.evaluate(el => el === document.activeElement), true);
                    const secondFocus = await focusStyle(second);

                    await page.keyboard.press('Enter');
                    await firstContent.waitFor({ state: 'hidden' });
                    await secondContent.waitFor({ state: 'visible' });
                    assert.equal(await second.evaluate(el => el === document.activeElement), true);
                    const opened = [await first.getAttribute('aria-expanded'), await second.getAttribute('aria-expanded')];
                    const expandedInAx = /\[expanded\]/.test(await second.ariaSnapshot());

                    await tabTo(page, fourth);
                    await page.keyboard.press('Space');
                    await fourthContent.waitFor({ state: 'visible' });
                    assert.equal(await secondContent.isVisible(), true, 'Other program blocks keep their own state');
                    const independent = [await second.getAttribute('aria-expanded'), await fourth.getAttribute('aria-expanded')];
                    await page.keyboard.press('Space');
                    await fourthContent.waitFor({ state: 'hidden' });
                    const collapsed = await fourth.getAttribute('aria-expanded');

                    scenario.diagnostic(JSON.stringify({ width, colorScheme, initial, opened, expandedInAx, independent, collapsed, firstFocus, secondFocus }));
                    assert.deepEqual({ initial, opened, expandedInAx, independent, collapsed }, {
                        initial: ['true', 'false'],
                        opened: ['false', 'true'],
                        expandedInAx: true,
                        independent: ['true', 'true'],
                        collapsed: 'false',
                    });
                    checkRing(firstFocus);
                    checkRing(secondFocus);
                } finally {
                    await page.close();
                }
            });
        }
    } finally {
        await browser.close();
    }
});
