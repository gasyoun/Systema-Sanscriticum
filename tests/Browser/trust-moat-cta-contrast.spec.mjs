// With a local Laravel server and built assets:
// BASE_URL=http://127.0.0.1:8000 node tests/Browser/trust-moat-cta-contrast.spec.mjs
import assert from 'node:assert/strict';
import { chromium } from 'playwright';

const base = new URL(process.env.BASE_URL ?? 'http://127.0.0.1:8000');
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Use a local Laravel server');
const catalog = new URL('/online', base);

async function measure(link) {
    return link.evaluate(async el => {
        await new Promise(resolve => requestAnimationFrame(resolve));
        await Promise.all(el.getAnimations().map(animation => animation.finished));

        const canvas = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
        function luminance(color) {
            canvas.clearRect(0, 0, 1, 1);
            canvas.fillStyle = color;
            canvas.fillRect(0, 0, 1, 1);
            const [r, g, b, alpha] = canvas.getImageData(0, 0, 1, 1).data;
            if (alpha !== 255) return null;

            const linear = value => {
                const s = value / 255;
                return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
            };
            return 0.2126 * linear(r) + 0.7152 * linear(g) + 0.0722 * linear(b);
        }

        const contrast = (a, b) => a === null || b === null
            ? 0
            : (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);

        let surface = null;
        for (let parent = el.parentElement; parent && surface === null; parent = parent.parentElement) {
            surface = luminance(getComputedStyle(parent).backgroundColor);
        }
        const style = getComputedStyle(el);
        const box = el.getBoundingClientRect();
        const outlineWidth = parseFloat(style.outlineWidth);
        const offset = parseFloat(style.outlineOffset);
        const border = offset + outlineWidth;
        return {
            text: contrast(luminance(style.color), luminance(style.backgroundColor)),
            hovered: el.matches(':hover'),
            focused: el.matches(':focus-visible') && el === document.activeElement,
            outline: contrast(luminance(style.outlineColor), surface),
            outlineVisible: style.outlineStyle === 'solid' && outlineWidth >= 2 && offset >= 2
                && box.left >= border && box.right + border <= innerWidth
                && box.top >= border && box.bottom + border <= innerHeight
                && el.contains(document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2)),
            size: [box.width, box.height],
        };
    });
}

const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH });
try {
    for (const width of [320, 390]) {
        const context = await browser.newContext({ viewport: { width, height: 800 }, serviceWorkers: 'block' });
        await context.route('**/*', route => new URL(route.request().url()).origin === base.origin
            && route.request().method() === 'GET' ? route.continue() : route.abort());
        const page = await context.newPage();
        const response = await page.goto(new URL('/pochemu-my', base).href);
        assert.equal(response.status(), 200);
        const cta = page.getByRole('link', { name: 'Посмотреть курсы', exact: true });
        assert.equal(new URL(await cta.getAttribute('href'), page.url()).href, catalog.href);

        await cta.scrollIntoViewIfNeeded();
        const normal = await measure(cta);
        await cta.hover();
        const hover = await measure(cta);
        await page.mouse.move(0, 0);
        await page.getByRole('navigation').filter({ hasText: 'Почему проверяет человек' })
            .getByRole('link', { name: 'Главная', exact: true }).focus();
        await page.keyboard.press('Tab');
        await cta.scrollIntoViewIfNeeded();
        const focus = await measure(cta);
        await cta.hover();
        const focusHover = await measure(cta);

        const states = { normal, hover, focus, focusHover };
        console.log(width, Object.fromEntries(Object.entries(states)
            .map(([state, result]) => [state, result.text.toFixed(2)])), 'outline', focus.outline.toFixed(2));
        for (const [state, result] of Object.entries(states)) {
            const label = `${width}px / ${state}`;
            assert.ok(result.text >= 4.5, `${label}: text contrast ${result.text} must be at least 4.5:1`);
            assert.equal(result.hovered, state === 'hover' || state === 'focusHover', label);
            assert.equal(result.focused, state === 'focus' || state === 'focusHover', label);
            assert.deepEqual(result.size, normal.size, label);
            if (result.focused) {
                assert.ok(result.outlineVisible && result.outline >= 3, `${label}: visible focus outline`);
            }
        }

        await page.keyboard.press('Enter');
        await page.waitForURL(catalog.href);
        await context.close();
    }
} finally {
    await browser.close();
}
