// H9302 — the three scenarios (Tab/Shift+Tab traversal, activation, Escape and focus return),
// the Lila table card replacement, the result records and the Markdown rendering of the
// keyboard-routes check. Driven by tests/Browser/keyboard-routes-ten.spec.mjs.
import { activeIs, activeKey, bodyActive, describeActive, judgeStop, newIssues, origin, summarize, tabTo, toStart, visible, waitVisible, walk } from './keyboard-routes-page.mjs';

let MODIFIER = 'Control';
let lecture = '';
let table = '';
// Route@width → key of the last element of the Tab order (locked in the spec).
let EXPECTED_LAST = {};

/** The route-independent inputs come from the spec: modifier, lecture and table paths, expected last elements. */
export function configureScenarios(config) {
    ({ modifier: MODIFIER, lecture, table, expectedLast: EXPECTED_LAST } = config);
}

export const results = [];

export function judgeIssues(result, issues, stopCount) {
    record(result, 'closed-container', issues.closed.length ? 'FAIL' : 'PASS',
        issues.closed.length ? 'Focus stops inside a closed or hidden container: ' + summarize(issues.closed) : `none of ${stopCount} stops`);
    record(result, 'offscreen', issues.offscreen.length ? 'FAIL' : 'PASS',
        issues.offscreen.length ? 'Focus stops outside the viewport without a visible label: ' + summarize(issues.offscreen) : `none of ${stopCount} stops`);
    record(result, 'focus-visible', issues.notVisible.length ? 'FAIL' : 'PASS',
        issues.notVisible.length ? ':focus-visible does not match: ' + summarize(issues.notVisible) : `all ${stopCount} stops match :focus-visible`);
    record(result, 'indicator', issues.noIndicator.length ? 'FAIL' : 'PASS',
        issues.noIndicator.length ? 'No outline and no box-shadow on: ' + summarize(issues.noIndicator) : `all ${stopCount} stops draw an outline or a shadow`);
    record(result, 'indicator-contrast', issues.lowIndicator.length ? 'FAIL' : 'PASS',
        issues.lowIndicator.length ? 'Focus outline contrast below 3:1: ' + summarize(issues.lowIndicator) : 'every outline is at least 3:1 against the adjacent background');
    record(result, 'form-border', issues.lowBorder.length ? 'FAIL' : issues.okBorder.length ? 'PASS' : 'N/A',
        issues.lowBorder.length ? 'Form field border contrast below 3:1: ' + summarize(issues.lowBorder)
            : issues.okBorder.length ? 'every bordered field is at least 3:1: ' + summarize(issues.okBorder)
                : 'No bordered form field on the route' + (issues.borderNA.length ? ': ' + summarize(issues.borderNA) : ''));
}

export const record = (result, check, status, detail) => {
    result.checks[check] = { status, detail };
    if (status === 'FAIL') result.failures.push({ check, detail: String(detail) });
    return status;
};
export const newResult = (route, width, scenario) => ({ id: route.id, url: route.url, role: route.role, width, scenario, checks: {}, failures: [], stops: [] });
export const finish = result => {
    result.status = result.failures.length ? 'FAIL' : Object.values(result.checks).some(check => check.status === 'PASS') ? 'PASS' : 'N/A';
    if (result.status === 'N/A' && !result.reason) result.reason = Object.values(result.checks).map(check => check.detail).join('; ');
    return result;
};

// Scenario 1 — Tab and Shift+Tab through the whole document.
export async function traversalScenario(page, route, width) {
    const result = newResult(route, width, 'traversal');
    const initial = await page.evaluate(describeActive);
    record(result, 'active-after-load', initial.body || !initial.closedBy && !initial.offscreen ? 'PASS' : 'FAIL',
        initial.body ? 'No element takes the focus on load' : 'Focus on load: ' + initial.key + (initial.offscreen ? ' (outside the viewport)' : '')
            + (initial.closedBy ? ' (' + initial.closedBy + ')' : ''));
    await toStart(page);
    await page.evaluate(() => { window.__h9302seen = new WeakSet(); });
    const issues = newIssues();
    const forward = await walk(page);
    result.stops = forward.stops.map(stop => stop.key);
    record(result, 'tab-order', forward.stops.length >= 3 && forward.left ? 'PASS' : 'FAIL',
        forward.stops.length + ' stops, ' + (forward.left ? 'then the focus leaves the document' : 'the focus never leaves the document'));
    forward.stops.forEach(stop => judgeStop(stop, issues));
    judgeIssues(result, issues, forward.stops.length);
    const last = forward.stops.at(-1);
    if (last) {
        const accepted = [EXPECTED_LAST[route.id + '@' + width]].flat();
        record(result, 'last-element', accepted.includes(last.key) ? 'PASS' : 'FAIL', `expected ${accepted.join(' | ')}; actual ${last.key}`);
    }
    if (forward.left && last) {
        await page.keyboard.press('Tab');
        record(result, 'wrap', await page.evaluate(() => document.activeElement === window.__h9302first) ? 'PASS' : 'FAIL',
            'Tab past the last element returns to the first: ' + await activeKey(page));
        await page.keyboard.press('Shift+Tab');
        if (await bodyActive(page)) await page.keyboard.press('Shift+Tab');
        const wrappedBack = await page.evaluate(() => document.activeElement === window.__h9302last);
        record(result, 'wrap-shift-tab', wrappedBack ? 'PASS' : 'FAIL', wrappedBack ? 'Shift+Tab from the first element returns to the last' : 'Shift+Tab from the first element lands on ' + await activeKey(page));
        if (wrappedBack) {
            // From the last element, back through the whole document with Shift+Tab.
            await page.evaluate(() => { window.__h9302seen = new WeakSet(); });
            const backwards = await walk(page, true);
            const back = backwards.stops.map(stop => stop.key);
            // The walk starts on the last element: Shift+Tab visits every other stop in reverse, then leaves the document.
            const expected = forward.stops.slice(0, -1).map(stop => stop.key).reverse();
            const mismatches = back.filter((key, index) => key !== expected[index]);
            record(result, 'shift-tab', backwards.left && back.length === expected.length && !mismatches.length ? 'PASS' : 'FAIL',
                `Shift+Tab through the document: ${back.length} of ${expected.length} stops, then the focus ${backwards.left ? 'leaves' : 'never leaves'} the document`
                + (mismatches.length ? '; order differs from the Tab order at: ' + summarize(mismatches) : ''));
        }
    } else {
        record(result, 'wrap', 'N/A', 'The Tab order does not reach the end of the document');
    }
    return finish(result);
}

// Scenario 2 — Enter / Space by element type, Ctrl or Meta on a slide link; typing is not activation.
export async function activationScenario(page, route, width, context, log) {
    const result = newResult(route, width, 'activation');
    const linkSelector = route.id === 'P5' ? 'a[href^="#slide-"]' : 'a[href]';
    if (!(await page.locator(linkSelector).count())) record(result, 'link-enter', 'N/A', 'No link on the route');
    else {
        const reached = await tabTo(page, linkSelector);
        if (!reached.reached) record(result, 'link-enter', 'FAIL', 'Enter on a link: ' + reached.reason);
        else {
            const href = await reached.target.getAttribute('href');
            const label = await activeKey(page);
            const target = new URL(href, origin);
            const before = page.url();
            log.requests.length = 0;
            await page.keyboard.press('Enter');
            await page.waitForTimeout(500);
            const followed = page.url() !== before || log.requests.includes(target.pathname + target.hash);
            record(result, 'link-enter', followed ? 'PASS' : 'FAIL', `Enter on ${label} (${href}) after ${reached.presses} Tab presses → `
                + (followed ? 'the link target was followed' : 'the link target was not followed'));
        }
    }

    if (route.id === 'P5') {
        await page.goto(origin + lecture, { waitUntil: 'domcontentloaded' });
        await toStart(page);
        const slide = await tabTo(page, 'a[href^="#slide-2"]');
        if (!slide.reached) record(result, 'slide-link-modifier', 'FAIL', MODIFIER + '+Enter on a slide link: ' + slide.reason);
        else {
            const before = page.url();
            await page.evaluate(() => { window.__h9302clicks = []; });
            const popupPromise = context.waitForEvent('page', { timeout: 4000 }).catch(() => null);
            await page.keyboard.press(MODIFIER + '+Enter');
            const popup = await popupPromise;
            const clicks = await page.evaluate(() => window.__h9302clicks);
            const kept = page.url() === before && await page.evaluate(() => location.hash === '');
            const notPrevented = clicks.length === 1 && clicks[0].prevented === false;
            record(result, 'slide-link-modifier', notPrevented && popup && kept ? 'PASS' : 'FAIL',
                `${MODIFIER}+Enter on a slide link: click defaultPrevented=${clicks[0]?.prevented}, new page opened=${!!popup}`
                + `, current tab URL unchanged=${kept}` + (popup ? `, new page ${popup.url().replace(origin, '')}` : ''));
            await popup?.close();
        }
    }

    if (!route.static) {
        const buttonSelector = 'button:visible';
        if (!(await page.locator(buttonSelector).count())) record(result, 'button-activation', 'N/A', 'No button on the route');
        else {
            await page.goto(origin + route.url, { waitUntil: 'domcontentloaded' });
            await toStart(page);
            const reached = await tabTo(page, buttonSelector);
            if (!reached.reached) record(result, 'button-activation', 'FAIL', 'Button: ' + reached.reason);
            else {
                const label = await activeKey(page);
                // A marker, not a locator: the activated control may leave the DOM or be re-rendered.
                const readState = () => page.evaluate(() => {
                    const el = document.querySelector('[data-h9302-button]');
                    return el ? el.getAttribute('aria-expanded') ?? el.getAttribute('aria-pressed') : 'removed';
                });
                await page.evaluate(() => document.activeElement.setAttribute('data-h9302-button', ''));
                const initial = await readState();
                const values = [];
                const trace = [];
                let kept = true;
                let left = '';
                log.blocked.length = 0;
                for (const key of ['Enter', 'Space']) {
                    await page.keyboard.press(key);
                    await page.waitForTimeout(150);
                    // Either read may meet the navigation the key started: both stay inside the try.
                    try {
                        values.push(await readState());
                        const after = await activeKey(page);
                        kept &&= after !== 'BODY';
                        trace.push(`${key} → focus ${after}` + (initial === null ? '' : `, state ${values.at(-1)}`));
                    } catch (error) {
                        // A submit button is confirmed by the request it sends; any other button that leaves the page is not judged in place.
                        const request = log.blocked.filter(entry => /^(POST|PUT|PATCH|DELETE) /.test(entry)).at(-1);
                        left = (request ? `${key} submits the form (${request}, intercepted offline)`
                            : `${key} leaves the page (${error.message.split(',')[0]}): a button that navigates`) + ' — the in-place state is not applicable';
                        break;
                    }
                }
                const toggled = values.length === 2 && (initial === null || (values[0] !== initial && values[0] !== 'removed' && values[1] === initial));
                const detail = `${label} after ${reached.presses} Tab presses; `;
                if (/^Enter submits|^Space submits/.test(left)) record(result, 'button-activation', 'PASS', detail + left);
                else if (left) record(result, 'button-activation', 'N/A', detail + left);
                else record(result, 'button-activation', kept && toggled ? 'PASS' : 'FAIL', detail + trace.join('; ') + (initial === null ? ' (no aria-expanded / aria-pressed to flip)' : ''));
            }
        }

        const fieldSelector = 'input:visible:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=submit]):not([type=button]):not([readonly]):not([disabled]), textarea:visible:not([readonly]):not([disabled])';
        if (!(await page.locator(fieldSelector).count())) record(result, 'field-typing', 'N/A', 'No text field on the route');
        else {
            await page.goto(origin + route.url, { waitUntil: 'domcontentloaded' });
            await toStart(page);
            const reached = await tabTo(page, fieldSelector);
            if (!reached.reached) record(result, 'field-typing', 'FAIL', 'Text field: ' + reached.reason);
            else {
                const label = await activeKey(page);
                await page.evaluate(() => document.activeElement.setAttribute('data-h9302-field', ''));
                await page.keyboard.type('a');
                const typed = await page.evaluate(() => {
                    const el = document.querySelector('[data-h9302-field]');
                    return el ? { value: el.value, focused: el === document.activeElement } : null;
                });
                const ok = !!typed && typed.value.endsWith('a') && typed.focused;
                record(result, 'field-typing', ok ? 'PASS' : 'FAIL', `Typing ${ok ? 'reaches' : 'does not reach'} ${label} after ${reached.presses} Tab presses; nothing is submitted`);
            }
        }
    }
    return finish(result);
}

// Scenario 3 — open a dialog from the keyboard, Escape, focus return.
export async function escapeScenario(page, route, width, html) {
    const result = newResult(route, width, 'escape');
    const dialogs = route.dialogs ?? [];
    if (!dialogs.length) {
        const markers = (html.match(/role="dialog"|<dialog\b|aria-modal="true"/g) ?? []).length;
        result.reason = `No dialog declared for the route; markup scan finds ${markers} dialog marker(s)`;
        result.checks.dialog = { status: 'N/A', detail: result.reason };
        return finish(result);
    }
    for (const dialog of dialogs) {
        const check = 'dialog «' + dialog.name + '»';
        await page.goto(origin + route.url, { waitUntil: 'domcontentloaded' });
        await toStart(page);
        const trigger = page.locator(dialog.trigger).first();
        if (!(await trigger.count()) || !(await visible(trigger))) {
            result.checks[check] = { status: 'N/A', detail: 'Trigger is not rendered at ' + width + 'px (mobile-only drawer or hidden control)' };
            continue;
        }
        const reached = await tabTo(page, dialog.trigger);
        if (!reached.reached) {
            record(result, check, 'FAIL', 'Trigger is not reachable with Tab: ' + reached.reason);
            continue;
        }
        const panel = dialog.panel ? page.locator(dialog.panel).first()
            : trigger.locator('xpath=ancestor::*[@x-data][1]').locator('xpath=.//*[contains(@*[name()=":class"], "isMobileFormOpen") and .//input]').first();
        if (!(await panel.count()) || (await visible(panel))) {
            result.checks[check] = { status: 'N/A', detail: 'The panel is already visible at ' + width + 'px: the desktop layout shows it permanently (no closed panel to open)' };
            continue;
        }
        await page.keyboard.press('Enter');
        if (!(await waitVisible(panel, true))) {
            record(result, check, 'FAIL', `Enter on the trigger after ${reached.presses} Tab presses does not open the panel`);
            continue;
        }
        await panel.evaluate(el => { el.setAttribute('data-h9302-panel', ''); });
        const inside = await page.evaluate(() => document.querySelector('[data-h9302-panel]').contains(document.activeElement));
        record(result, check + ': focus enters', inside ? 'PASS' : 'FAIL', inside ? 'Focus moves into the open panel' : 'Focus stays outside the open panel: ' + await activeKey(page));
        await page.keyboard.press('Escape');
        const closed = await waitVisible(panel, false);
        record(result, check + ': Escape', closed ? 'PASS' : 'FAIL', closed ? 'Escape closes the panel' : 'Escape does not close the panel');
        const returned = await activeIs(page, trigger);
        record(result, check + ': focus return', returned ? 'PASS' : 'FAIL', returned ? 'Focus returns to the trigger' : 'After Escape the focus is on ' + await activeKey(page));
    }
    return finish(result);
}

// Lila table: replacing a placed card must keep the focus in the grid (PR 5774).
export async function lilaReplacement(page) {
    const route = { id: 'L1', url: table, role: 'guest' };
    const result = newResult(route, page.viewportSize().width, 'lila-card-replacement');
    const first = page.locator('.pool .card').first();
    const firstId = await first.getAttribute('data-id');
    const secondId = await page.locator('.pool .card').nth(1).getAttribute('data-id');
    const second = page.locator(`.pool .card[data-id="${secondId}"]`);
    const slot = page.locator('td.fillable').first();
    const placed = slot.locator('.card');
    const step = async (name, target, key) => {
        let presses = 0;
        while (presses < 80 && !(await activeIs(page, target))) {
            await page.keyboard.press('Tab');
            presses++;
        }
        if (!(await activeIs(page, target))) return record(result, name, 'FAIL', 'Not reached with Tab: ' + key);
        await page.keyboard.press(key);
        return record(result, name, 'PASS', `${key} on ${await activeKey(page)} after ${presses} Tab presses`);
    };
    await toStart(page);
    await step('select-first-card', first, 'Enter');
    await step('place-first-card', slot, 'Space');
    record(result, 'first-card-placed', await placed.getAttribute('data-id') === firstId ? 'PASS' : 'FAIL', 'The first cell holds card ' + firstId);
    await step('select-second-card', second, 'Enter');
    await step('replace-from-placed-card', placed, 'Enter');
    const focus = await page.evaluate(() => {
        const el = document.activeElement;
        return { body: el === document.body, tag: el.tagName.toLowerCase(), html: el.outerHTML.slice(0, 100) };
    });
    const replaced = await placed.getAttribute('data-id') === secondId;
    const returned = await page.locator(`.pool .card[data-id="${firstId}"]`).count() === 1;
    const status = replaced && returned && !focus.body ? 'PASS' : 'FAIL';
    record(result, 'replacement-keeps-focus', status, `Card ${secondId} replaced card ${firstId}=${replaced}, the first card is back in the pool=${returned}, document.activeElement=${focus.body ? 'BODY' : focus.tag}`
        + (focus.body ? '' : ' ' + focus.html));
    return finish(result);
}


// A scenario that cannot be executed is reported, never silently skipped.
export async function attempt(route, width, scenario, run) {
    try {
        return await run();
    } catch (error) {
        const result = newResult(route, width, scenario);
        record(result, scenario, 'ERROR', String(error.message).split('\n')[0] + ' @ ' + (String(error.stack).split('\n')[1] || '').trim().slice(0, 120));
        result.failures.push({ check: scenario, detail: result.checks[scenario].detail });
        result.reason = result.checks[scenario].detail;
        result.status = 'ERROR';
        return result;
    }
}
