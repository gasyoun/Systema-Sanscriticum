import assert from 'node:assert/strict';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const base = new URL(process.env.BASE_URL ?? 'http://127.0.0.1:18830');
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Use a disposable local Laravel app');
const cases = [
    ['/forgot-password', 'Проверить email и войти', '/forgot-password'],
    ['/reset-password/synthetic-test-form?email=learner%40example.test', 'Сохранить новый пароль', '/reset-password'],
];
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });
after(() => browser.close());

function contrast(colors) {
    const luma = rgb => rgb.match(/\d+/g).slice(0, 3).map(Number)
        .map(c => ((c /= 255) <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4))
        .reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
    const [light, dark] = colors.map(luma).sort((a, b) => b - a);
    return (light + 0.05) / (dark + 0.05);
}

for (const [url, label, action] of cases) {
    for (const width of [320, 390, 1280]) {
        test(label + ' at ' + width + ' px', async () => {
            const page = await browser.newPage({ viewport: { width, height: 900 }, serviceWorkers: 'block' });
            try {
                await page.route('**/*', route => {
                    const req = route.request();
                    return new URL(req.url()).origin === base.origin && req.method() === 'GET'
                        ? route.continue()
                        : route.abort();
                });
                assert.equal((await page.goto(new URL(url, base).href)).status(), 200);
                const button = page.getByRole('button', { name: label, exact: true });
                const appearance = async () => button.evaluate(el => {
                    const css = getComputedStyle(el);
                    return {
                        colors: [css.color, css.backgroundColor],
                        outline: css.outlineStyle,
                        offset: parseFloat(css.outlineOffset),
                        width: parseFloat(css.outlineWidth),
                    };
                });
                assert.equal(await button.evaluate(el => el.form.method), 'post');
                assert.equal(await button.evaluate(el => new URL(el.form.action).pathname), action);
                const normal = await appearance();
                for (let i = 0; i < 20; i++) {
                    if (await button.evaluate(el => document.activeElement === el)) break;
                    await page.keyboard.press('Tab');
                }
                assert.equal(await button.evaluate(el => document.activeElement === el), true);
                const focus = await appearance();
                await button.hover();
                await button.evaluate(async el => {
                    await Promise.all(el.getAnimations().map(anim => anim.finished));
                });
                const hover = await appearance();
                const ratios = [normal, focus, hover].map(x => contrast(x.colors));
                console.log(label, width, ratios.map(x => Number(x.toFixed(2))));
                assert.ok(ratios.every(x => x >= 4.5), 'Submit text is readable in all three states');
                assert.equal(focus.outline, 'solid');
                assert.ok(focus.width >= 2 && focus.offset >= 2);
            } finally {
                await page.close();
            }
        });
    }
}
