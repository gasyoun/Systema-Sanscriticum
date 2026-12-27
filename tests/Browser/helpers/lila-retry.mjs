// H9299 — shared Playwright helper for the Lila exercise recovery matrix.
//
// One synthetic static issuer per exercise: every request is answered from
// public/ in memory, anything else (other origins, non-GET, unknown paths)
// is blocked and recorded. Nothing here reaches a server, a network or a DB.
//
// Reuses the checks of PR 5372 (varnamala pilot), 5346 (roots, ligatures)
// and 5356 (cloze): asset allowlist, data/engine failure injection, Tab to
// the retry button, Enter recovery, card/field count, Reset, no page crash.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

export const ORIGIN = 'http://lila.test';
export const publicRoot = new URL('../../../public/', import.meta.url);

const TYPES = { html: 'text/html; charset=utf-8', js: 'text/javascript; charset=utf-8', css: 'text/css; charset=utf-8' };

// A JSON error document served where the data script is expected.
export const INVALID_PAYLOAD = '{"error":"bad_gateway","message":"upstream returned a document instead of exercise data"}';

// Runs before any page script in every document of the context.
const INSTRUMENT = () => {
    const log = (window.__h9299 = { errors: [], retryClickHandlers: 0 });
    window.addEventListener('error', event => {
        // Resource load failures (script/link/img) carry no message; they are expected
        // under injection and are recorded by the router instead.
        if (!event || !event.message) return;
        log.errors.push({ message: event.message, filename: event.filename || '', line: event.lineno || 0 });
    }, true);
    window.addEventListener('unhandledrejection', event => {
        const reason = event && event.reason;
        log.errors.push({ message: 'unhandledrejection: ' + (reason && reason.message ? reason.message : reason), filename: '', line: 0 });
    });
    const add = EventTarget.prototype.addEventListener;
    EventTarget.prototype.addEventListener = function (type, ...rest) {
        if (type === 'click' && this && typeof this.id === 'string' && this.id.endsWith('-retry')) log.retryClickHandlers++;
        return add.call(this, type, ...rest);
    };
};

const READ_PAGE = () => {
    const visible = element => element.getClientRects().length > 0;
    return {
        url: location.href,
        heading: (document.querySelector('h1') || { innerText: '' }).innerText.trim(),
        documentLang: document.documentElement.lang,
        statuses: [...document.querySelectorAll('[role="status"]')].filter(visible).map(el => ({ text: el.innerText.trim(), lang: el.getAttribute('lang') })),
        retryButtons: [...document.querySelectorAll('button')].filter(el => visible(el) && /-retry$/.test(el.id)).map(el => el.innerText.trim()),
        retryClickHandlers: window.__h9299 ? window.__h9299.retryClickHandlers : null,
        errors: window.__h9299 ? window.__h9299.errors.slice() : [],
    };
};

/**
 * Open one isolated exercise session.
 *
 * @param {import('playwright').Browser} browser
 * @param {object} exercise registry row
 * @param {{ locale?: 'ru'|'en' }} options
 */
export async function openExercise(browser, exercise, options = {}) {
    const url = ORIGIN + exercise.path;
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
    const failures = new Map();
    const files = new Map(exercise.assets.map(entry => [entry.path, entry.file]));
    if (exercise.data) files.set(exercise.data, exercise.dataFile);
    const log = { blocked: [] };
    let mutation = null;
    let navigations = 0;
    const items = () => (exercise.count.role ? page.getByRole(exercise.count.role) : page.locator(exercise.count.selector));

    await context.addInitScript(INSTRUMENT);
    if (options.locale) {
        await context.addInitScript(value => localStorage.setItem('sgx_locale_v1', value), options.locale);
    }

    await context.route('**/*', async route => {
        const request = route.request();
        const { origin, pathname } = new URL(request.url());
        const nonGet = request.method() !== 'GET';
        const external = origin !== ORIGIN;
        const file = files.get(pathname) || (pathname === exercise.path ? exercise.html : null);
        const type = file ? TYPES[file.split('.').at(-1)] : null;
        if (nonGet || external || !type) {
            log.blocked.push((nonGet ? 'non-GET ' + request.method() + ' ' : external ? 'external ' : 'not-issued ') + (external ? request.url() : pathname));
            return route.abort();
        }

        // Negative control (verifier step): the served copy of the exercise
        // loses its Retry handler. public/ is never touched.
        if (mutation && pathname === exercise.path) {
            const source = await readFile(new URL(file, publicRoot), 'utf8');
            if (!MUTATIONS[mutation.name].test(source)) throw new Error('mutation line not found in ' + file);
            mutation.applied++;
            return route.fulfill({ contentType: type, body: source.replace(MUTATIONS[mutation.name], '') });
        }

        const mode = failures.get(pathname);
        if (mode === '503') return route.fulfill({ status: 503, body: '' });
        if (mode === 'invalid') return route.fulfill({ contentType: 'application/json', body: INVALID_PAYLOAD });
        if (mode === 'empty') return route.fulfill({ contentType: type, body: exercise.emptyBody });
        return route.fulfill({ contentType: type, body: await readFile(new URL(file, publicRoot)) });
    });

    const page = await context.newPage();
    page.setDefaultTimeout(4000);
    page.on('framenavigated', frame => {
        if (frame === page.mainFrame()) navigations++;
    });

    const read = () => page.evaluate(READ_PAGE);
    // Errors raised by page or engine code. While the data payload itself is
    // corrupted, the browser's parse error belongs to the injected file.
    const pageErrors = async () => {
        const state = await read();
        const payload = exercise.data && failures.get(exercise.data) === 'invalid';
        return state.errors.filter(error => !(payload && error.filename.indexOf(exercise.data) !== -1));
    };
    const settle = () => page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));

    return {
        url,
        page,
        context,
        log,
        get navigations() {
            return navigations;
        },
        read,
        pageErrors,
        async close() {
            await context.close();
        },
        /** Inject a failure for one asset: '503' | 'empty' | 'invalid'. */
        fail(path, mode) {
            failures.set(path, mode);
        },
        restore() {
            failures.clear();
        },
        async goto() {
            await page.goto(url, { waitUntil: 'load' });
            return read();
        },
        async reload() {
            await page.reload({ waitUntil: 'load' });
            return read();
        },
        /** Count cards or fields through the exercise's own selector. */
        count() {
            return items().count();
        },
        /** Tab until the Retry button owns the focus; returns the presses used. */
        async focusRetry() {
            const retry = page.locator(exercise.retry);
            await retry.waitFor({ state: 'visible' });
            for (let n = 1; n <= 8; n++) {
                await page.keyboard.press('Tab');
                if (await retry.evaluate(el => el === document.activeElement)) return n;
            }
            return 0;
        },
        /** Press Enter on the focused Retry button and wait for the reload. */
        async pressEnter() {
            navigations = 0;
            await Promise.all([page.waitForEvent('load'), page.keyboard.press('Enter')]);
            await settle();
            return navigations;
        },
        /** The Reset control, activated from the keyboard. */
        async resetByKeyboard(name) {
            const reset = page.getByRole('button', { name }).first();
            await reset.waitFor({ state: 'visible' });
            await reset.focus();
            await page.keyboard.press('Enter');
            await settle();
            return items().count();
        },
        mutate(name) {
            mutation = { name, applied: 0 };
        },
        mutation: () => mutation,
    };
}

const MUTATIONS = {
    'retry-handler-removed': /[a-z]+\.addEventListener\("click", function \(\) \{ window\.location\.reload\(\); \}\);\n/,
};

/** Healthy load: heading and the number of cards or fields before any failure. */
export async function baseline(session, exercise) {
    const state = await session.read();
    const count = await session.count();
    assert.equal(count, exercise.count.equals, 'healthy load shows the expected number of cards or fields');
    assert.deepEqual(state.retryButtons, [], 'healthy load has no Retry button');
    assert.deepEqual(state.statuses.filter(s => exercise.message.ru.test(s.text)), [], 'healthy load has no error status');
    assert.deepEqual(await session.pageErrors(), [], 'healthy load raises no error');
    return { heading: state.heading, count, documentLang: state.documentLang };
}

/** The page shows exactly one localized error and one Retry button wired once. */
export async function expectFailed(session, exercise, baseline, locale) {
    const state = await session.read();
    const errors = state.statuses.filter(s => exercise.message[locale].test(s.text));
    assert.equal(errors.length, 1, 'exactly one error status is visible');
    assert.deepEqual(state.retryButtons, [exercise.retryLabel[locale]], 'exactly one Retry button with a localized label');
    if (exercise.locales.includes('en')) {
        assert.equal(errors[0].lang, locale, 'the error status carries the preserved language');
    }
    assert.equal(state.heading, baseline.heading, 'the heading keeps the selected language through the failure');
    assert.equal(state.documentLang, baseline.documentLang, 'the document language is unchanged by the failure');
    assert.equal(state.retryClickHandlers, 1, 'the Retry button has exactly one click handler');
    assert.deepEqual(await session.pageErrors(), [], 'no error outside the injected data payload');
    assert.deepEqual(session.log.blocked.filter(line => line.startsWith('non-GET')), [], 'the failure path must not attempt POST or other non-GET requests');
    return state;
}

/** The resource is back: same heading, same number of cards or fields, no Retry left. */
export async function expectRecovered(session, exercise, baseline) {
    const state = await session.read();
    assert.deepEqual(state.retryButtons, [], 'no Retry button stays after recovery');
    assert.deepEqual(state.statuses.filter(s => exercise.message.ru.test(s.text) || exercise.message.en.test(s.text)), [], 'no error status stays after recovery');
    assert.equal(state.heading, baseline.heading, 'the heading is the same as before the failure');
    assert.equal(await session.count(), baseline.count, 'the same number of cards or fields is back');
    assert.deepEqual(await session.pageErrors(), [], 'no error outside the injected data payload');
    assert.deepEqual(session.log.blocked.filter(line => line.startsWith('non-GET')), [], 'the exercise must not attempt POST or other non-GET requests');
    return state;
}
