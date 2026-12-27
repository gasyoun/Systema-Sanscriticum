// H9302 — page-level primitives of the keyboard-routes check: offline rendering of the Blade
// routes, one isolated page per scenario, the in-page descriptor of document.activeElement,
// the per-stop judgements and the keyboard walks. Used by helpers/keyboard-routes-scenarios.mjs
// and tests/Browser/keyboard-routes-ten.spec.mjs. Nothing here reaches a server or a network.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { existsSync, mkdtempSync, rmSync, statSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

export const root = fileURLToPath(new URL('../../../', import.meta.url));
export const fixture = fileURLToPath(new URL('../fixtures/keyboard-routes-ten-fixture.php', import.meta.url));
export const origin = 'https://audit.test';

export function renderRoutes() {
    const views = mkdtempSync(join(tmpdir(), 'keyboard-routes-views-'));
    try {
        const output = execFileSync(process.env.PHP_BINARY || 'php', [fixture], {
            cwd: root, encoding: 'utf8', timeout: 180_000, maxBuffer: 64 * 1024 * 1024,
            env: {
                PATH: process.env.PATH, HOME: process.env.HOME, SystemRoot: process.env.SystemRoot,
                APP_ENV: 'testing', APP_URL: origin, APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
                DB_CONNECTION: 'sqlite', DB_DATABASE: ':memory:', CACHE_DRIVER: 'array', CACHE_STORE: 'array',
                SESSION_DRIVER: 'array', MAIL_MAILER: 'array', QUEUE_CONNECTION: 'sync',
                LOG_CHANNEL: 'null', VIEW_COMPILED_PATH: views,
            },
        });
        const line = output.split('\n').find(part => part.startsWith('__H9302_JSON__'));
        assert.ok(line, 'fixture printed the route map; output tail: ' + output.slice(-400));
        return JSON.parse(line.slice('__H9302_JSON__'.length)).routes;
    } finally {
        rmSync(views, { recursive: true, force: true });
    }
}

export function publicFile(pathname) {
    if (pathname.includes('..')) return null;
    for (const candidate of [join(root, 'public', pathname), join(root, 'public', pathname, 'index.html')]) {
        if (existsSync(candidate) && statSync(candidate).isFile()) return candidate;
    }
    return null;
}

// One isolated page per scenario: same-origin GETs are answered from the rendered map
// and public/, everything else is blocked and listed in the result.
export async function openPage(browser, route, html, width, log) {
    const context = await browser.newContext({ viewport: { width, height: 900 }, serviceWorkers: 'block' });
    await context.addInitScript(() => {
        window.__h9302clicks = [];
        // Window is the last stop of the bubble phase: defaultPrevented reflects the page handlers.
        window.addEventListener('click', event => window.__h9302clicks.push({
            href: event.target.closest?.('a')?.getAttribute('href') ?? null,
            prevented: event.defaultPrevented,
        }), false);
    });
    const pathname = new URL(route.url, origin).pathname;
    await context.route('**/*', async request => {
        const url = new URL(request.request().url());
        if (request.request().method() !== 'GET') {
            log.blocked.push(request.request().method() + ' ' + url.pathname);
            return request.abort();
        }
        if (url.origin !== origin) {
            log.blocked.push('external ' + url.hostname + url.pathname);
            return request.abort();
        }
        if (!route.static && url.pathname === pathname) {
            return request.fulfill({ contentType: 'text/html; charset=UTF-8', body: html });
        }
        if (url.pathname === '/livewire/livewire.min.js') {
            return request.fulfill({ path: join(root, 'vendor/livewire/livewire/dist/livewire.min.js'), contentType: 'text/javascript' });
        }
        const file = publicFile(url.pathname);
        if (file) return request.fulfill({ path: file });
        log.blocked.push('not issued ' + url.pathname);
        return request.abort();
    });
    const page = await context.newPage();
    page.setDefaultTimeout(5000);
    page.setDefaultNavigationTimeout(30_000);
    page.on('pageerror', error => log.pageErrors.push(error.message.slice(0, 200)));
    page.on('request', request => log.requests.push(new URL(request.url()).pathname + new URL(request.url()).hash));
    await page.goto(origin + route.url, { waitUntil: 'domcontentloaded' });
    await page.evaluate(async () => {
        await document.fonts.ready;
        if (document.querySelector('[x-data]')) {
            for (let n = 0; n < 40 && !window.Alpine?.version; n++) await new Promise(resolve => setTimeout(resolve, 50));
            for (let n = 0; n < 40 && !document.querySelector('[x-data]')?._x_dataStack; n++) await new Promise(resolve => setTimeout(resolve, 50));
        }
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    });
    // A page may re-render after load (the lecture swaps part of its content): the first key press waits until the DOM is quiet.
    await page.waitForLoadState('load');
    await page.evaluate(() => new Promise(resolve => {
        const start = performance.now();
        let last = start;
        const observer = new MutationObserver(() => { last = performance.now(); });
        observer.observe(document.documentElement, { childList: true, subtree: true });
        const tick = () => {
            if (performance.now() - last >= 800 || performance.now() - start >= 6000) {
                observer.disconnect();
                resolve();
                return;
            }
            setTimeout(tick, 100);
        };
        tick();
    }));
    return { context, page, log };
}

// Evaluated in the page: one descriptor of document.activeElement.
export function describeActive() {
    const el = document.activeElement;
    if (!el || el === document.body || el === document.documentElement) return { body: true };
    const text = value => (value || '').replace(/\s+/g, ' ').trim();
    const style = getComputedStyle(el);
    // Focus scrolls the element into view with a smooth animation on some routes: measure the final position.
    el.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'instant' });
    const rect = el.getBoundingClientRect();
    let closedBy = null;
    const backgrounds = [];
    for (let node = el; node; node = node.parentElement) {
        if (node.getAttribute('aria-hidden') === 'true') closedBy ??= 'aria-hidden="true"';
        if (node.hasAttribute('inert')) closedBy ??= 'inert';
        if (getComputedStyle(node).visibility === 'hidden') closedBy ??= 'visibility:hidden';
        backgrounds.unshift(getComputedStyle(node).backgroundColor);
    }
    const label = el.labels && el.labels[0];
    const name = text(el.getAttribute('aria-label') || (label ? label.innerText : '') || el.getAttribute('placeholder')
        || el.getAttribute('title') || el.innerText || el.getAttribute('name') || '');
    const context = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
    const pixel = () => [...context.getImageData(0, 0, 1, 1).data].slice(0, 3);
    const paint = color => { context.fillStyle = color; context.fillRect(0, 0, 1, 1); };
    context.fillStyle = '#fff';
    context.fillRect(0, 0, 1, 1);
    backgrounds.slice(0, -1).forEach(paint);
    const outer = pixel();
    paint(backgrounds.at(-1));
    const own = pixel();
    const field = /^(INPUT|SELECT|TEXTAREA)$/.test(el.tagName) && !/^(hidden|checkbox|radio|button|submit|reset)$/.test(el.type);
    paint(style.borderTopColor);
    const border = pixel();
    paint(style.outlineColor);
    const outline = pixel();
    const labelRect = label ? label.getBoundingClientRect() : null;
    const onScreen = box => box.width > 0 && box.height > 0 && box.right > 0 && box.bottom > 0 && box.left < innerWidth && box.top < innerHeight;
    const labelShown = !!label && getComputedStyle(label).visibility === 'visible' && onScreen(labelRect);
    const seen = window.__h9302seen ?? (window.__h9302seen = new WeakSet());
    const repeat = seen.has(el);
    seen.add(el);
    return {
        body: false, repeat,
        key: el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (name ? ' "' + text(name).slice(0, 48) + '"' : ''),
        state: el.hasAttribute('aria-expanded') ? el.getAttribute('aria-expanded') : el.hasAttribute('aria-pressed') ? el.getAttribute('aria-pressed') : null,
        href: el.getAttribute('href'),
        focusVisible: el.matches(':focus-visible'), closedBy,
        // A field moved out of the viewport is hidden unless its own label still shows the indicator.
        offscreen: !onScreen(rect) && !labelShown,
        indicator: (style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0) || style.boxShadow !== 'none',
        // The UA ring (outline-style: auto) is two-tone; its contrast is not a single-colour measurement.
        outlineDrawn: style.outlineStyle === 'solid' && parseFloat(style.outlineWidth) > 0,
        field: field ? { style: style.borderTopStyle, width: parseFloat(style.borderTopWidth) } : null,
        colors: { outer, own, border, outline },
    };
}

export const luminance = rgb => rgb.map(value => value / 255)
    .map(value => value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4)
    .reduce((sum, value, index) => sum + value * [0.2126, 0.7152, 0.0722][index], 0);
export const contrast = (a, b) => (Math.max(luminance(a), luminance(b)) + 0.05) / (Math.min(luminance(a), luminance(b)) + 0.05);
export const ratio = value => Math.round(value * 100) / 100;
export const newIssues = () => ({ closed: [], offscreen: [], notVisible: [], noIndicator: [], lowIndicator: [], lowBorder: [], okBorder: [], borderNA: [] });
export const summarize = list => list.slice(0, 4).join('; ') + (list.length > 4 ? '; … +' + (list.length - 4) : '');

export function judgeStop(stop, issues) {
    if (stop.closedBy) issues.closed.push(stop.key + ' (' + stop.closedBy + ')');
    if (stop.offscreen) issues.offscreen.push(stop.key);
    if (!stop.focusVisible) issues.notVisible.push(stop.key);
    if (!stop.indicator) issues.noIndicator.push(stop.key);
    else if (stop.outlineDrawn) {
        const value = contrast(stop.colors.outer, stop.colors.outline);
        if (value < 3) issues.lowIndicator.push(stop.key + ' ' + ratio(value) + ':1');
    }
    if (stop.field) {
        if (stop.field.style === 'none' || stop.field.width === 0) issues.borderNA.push(stop.key + ' (no border)');
        else {
            const value = contrast(stop.colors.own, stop.colors.border);
            (value < 3 ? issues.lowBorder : issues.okBorder).push(stop.key + ' ' + ratio(value) + ':1');
        }
    }
}

export const bodyActive = page => page.evaluate(() => document.activeElement === document.body || document.activeElement === null);
export const activeIs = (page, locator) => locator.evaluate(el => el === document.activeElement);
export const activeKey = page => page.evaluate(() => {
    const el = document.activeElement;
    return !el || el === document.body ? 'BODY' : el.tagName.toLowerCase() + (el.id ? '#' + el.id : '')
        + ' "' + (el.getAttribute('aria-label') || el.innerText || el.getAttribute('name') || '').replace(/\s+/g, ' ').trim().slice(0, 48) + '"';
});

// Back to the first element of the document: Shift+Tab until the focus leaves it.
export async function toStart(page) {
    for (let n = 0; n < 80; n++) {
        if (await bodyActive(page)) return true;
        await page.keyboard.press('Shift+Tab');
    }
    return false;
}

// Walk the Tab order with real key presses until the focus leaves the document.
export async function walk(page, backwards = false, max = 400) {
    const stops = [];
    for (let n = 0; n < max; n++) {
        await page.keyboard.press(backwards ? 'Shift+Tab' : 'Tab');
        const stop = await page.evaluate(describeActive);
        if (stop.body) return { stops, left: true };
        if (stop.repeat) return { stops, left: false };
        if (!stops.length) await page.evaluate(() => { window.__h9302first = document.activeElement; });
        await page.evaluate(() => { window.__h9302last = document.activeElement; });
        stops.push(stop);
    }
    return { stops, left: false };
}

export async function tabTo(page, selector, max = 300) {
    const target = page.locator(selector).first();
    if (!(await target.count())) return { reached: false, reason: 'no element matches ' + selector };
    for (let n = 1; n <= max; n++) {
        await page.keyboard.press('Tab');
        const state = await target.evaluate(el => el === document.activeElement ? 'hit' : document.activeElement === document.body ? 'left' : 'no');
        if (state === 'hit') return { reached: true, presses: n, target };
        if (state === 'left') return { reached: false, reason: 'the Tab order leaves the document before ' + selector, target };
    }
    return { reached: false, reason: 'not reached within ' + max + ' Tab presses: ' + selector, target };
}

export const visible = locator => locator.evaluate(el => el.getClientRects().length > 0 && getComputedStyle(el).visibility === 'visible');
export async function waitVisible(locator, state) {
    for (let n = 0; n < 30; n++) {
        if ((await visible(locator)) === state) return true;
        await new Promise(resolve => setTimeout(resolve, 100));
    }
    return false;
}

