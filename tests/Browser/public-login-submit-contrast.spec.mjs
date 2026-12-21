// npm run build, start the local Laravel app, then run:
// BASE_URL=http://127.0.0.1:8000 node --test tests/Browser/public-login-submit-contrast.spec.mjs
// For LOGIN_SKIN=dark run php tests/fixtures/public-login-contrast-fixture.php on a separate, migrated temporary SQLite DB.
import assert from 'node:assert/strict';
import test from 'node:test';
import { chromium } from 'playwright';

const base = new URL(process.env.BASE_URL ?? 'http://127.0.0.1:8000');
const skin = process.env.LOGIN_SKIN ?? 'light';
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Use a local Laravel server');
assert.ok(['light', 'dark'].includes(skin));

function rgba(value) {
    return [...value.matchAll(/rgba?\(\s*([\d.]+),\s*([\d.]+),\s*([\d.]+)(?:,\s*([\d.]+))?\s*\)/g)]
        .map(([, r, g, b, a]) => [Number(r), Number(g), Number(b), Number(a ?? 1)]);
}

function relativeLuminance(color) {
    const linear = color.map(channel => {
        const s = channel / 255;
        return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * linear[0] + 0.7152 * linear[1] + 0.0722 * linear[2];
}

function minimumWhiteTextContrast(style) {
    assert.deepEqual(rgba(style.color)[0], [255, 255, 255, 1]);
    const backgrounds = rgba(style.image === 'none' ? style.background : style.image);
    assert.ok(backgrounds.length > 0 && backgrounds.every(color => color[3] === 1));
    const overlay = rgba(style.sheen);
    const brightness = Number(style.filter.match(/brightness\(([\d.]+)\)/)?.[1] ?? 1);
    // Upper-bound the background brightness over the whole button, including
    // every gradient stop and the brightest point of the moving white sheen.
    const upperBound = [0, 1, 2].map(channel => {
        const background = Math.max(...backgrounds.map(color => color[channel]));
        const layer = Math.max(background, ...overlay.map(color => background * (1 - color[3]) + color[channel] * color[3]));
        return Math.min(255, layer * brightness);
    });
    return 1.05 / (relativeLuminance(upperBound) + 0.05);
}

async function styleOf(button) {
    return button.evaluate(element => {
        const current = getComputedStyle(element);
        const after = getComputedStyle(element, '::after');
        return {
            color: current.color,
            image: current.backgroundImage,
            background: current.backgroundColor,
            filter: current.filter,
            sheen: after.animationName === 'none' || after.display === 'none' ? 'none' : after.backgroundImage,
            fontSize: current.fontSize,
            keyboard: element.matches(':focus-visible'),
            outline: current.outlineStyle,
            outlineWidth: Number.parseFloat(current.outlineWidth),
            outlineOffset: Number.parseFloat(current.outlineOffset),
            outlineColor: current.outlineColor,
        };
    });
}

test('the public login submit remains readable in the ' + skin + ' card', async t => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });

    try {
        for (const width of [320, 390, 1280]) {
            await t.test(width + 'px', async scenario => {
                const page = await browser.newPage({ viewport: { width, height: 900 }, serviceWorkers: 'block' });

                try {
                    await page.route('**/*', route => {
                        const request = route.request();
                        return new URL(request.url()).origin === base.origin && request.method() === 'GET'
                            ? route.continue()
                            : route.abort();
                    });
                    const guest = new URL('/dvaram', base).href;
                    const login = new URL('/login', base).href;
                    const response = await page.goto(guest, { waitUntil: 'domcontentloaded' });
                    assert.equal(response?.status(), 200);
                    assert.equal(page.url(), login);
                    assert.equal(response.request().redirectedFrom()?.url(), guest);
                    assert.equal(await page.locator('.lt-login-card.lt-dark').count(), skin === 'dark' ? 1 : 0);

                    const form = page.locator('#login-form');
                    const button = form.locator('button[type="submit"]');
                    assert.equal(await form.getAttribute('method'), 'POST');
                    assert.equal(await form.getAttribute('action'), login);
                    assert.equal((await button.textContent()).trim(), 'Войти в кабинет');
                    await page.evaluate(() => document.fonts.ready);
                    assert.equal(await button.evaluate(element => getComputedStyle(element).fontSize), '12px');
                    const box = await button.boundingBox();
                    assert.ok(box && box.x >= 0 && box.x + box.width <= width + 1);

                    const normal = await styleOf(button);
                    for (let count = 0; count < 60 && !await button.evaluate(el => el === document.activeElement); count++) {
                        await page.keyboard.press('Tab');
                    }
                    const focus = await styleOf(button);
                    assert.equal(focus.keyboard, true);
                    await button.hover();
                    await button.evaluate(element => Promise.all(element.getAnimations().map(animation => animation.finished)));
                    const hoverFocus = await styleOf(button);
                    await page.keyboard.press('Tab');
                    const hover = await styleOf(button);
                    assert.equal(hoverFocus.keyboard, true);
                    assert.equal(hover.keyboard, false);

                    const styles = { normal, focus, hover, hoverFocus };
                    const contrasts = Object.fromEntries(Object.entries(styles)
                        .map(([state, data]) => [state, minimumWhiteTextContrast(data)]));
                    scenario.diagnostic(JSON.stringify({ width, skin, styles, contrasts }));
                    for (const [state, contrast] of Object.entries(contrasts)) {
                        assert.ok(contrast >= 4.5, state + ': expected 4.5:1 or better, received ' + contrast.toFixed(3));
                    }
                    assert.equal(focus.outline, 'solid');
                    assert.ok(focus.outlineWidth >= 2 && focus.outlineOffset >= 2);
                } finally {
                    await page.close();
                }
            });
        }
    } finally {
        await browser.close();
    }
});
