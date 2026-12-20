import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { setImmediate as settle } from 'node:timers/promises';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/js/pwa-install-controls.js', import.meta.url), 'utf8');
const blade = readFileSync(new URL('../../resources/views/components/pwa-install-controls.blade.php', import.meta.url), 'utf8');

function model({ secure = true, standalone = false, apple = false, publicPage = false,
    visibleButton = true, cssVisibility = 'visible', visibilityState = 'visible', missing = false,
    inertAncestor = false, hiddenAncestor = false, fieldsetDisabled = false, attached = true } = {}) {
    const win = new EventTarget();
    const media = new EventTarget();
    media.matches = standalone;
    const document = new EventTarget();
    Object.assign(document, { activeElement: null, visibilityState });
    const flags = { inertAncestor, hiddenAncestor, fieldsetDisabled, attached };
    const watches = new Set();
    class Element extends EventTarget {
        hidden = false;
        disabled = false;
        open = false;
        textContent = '';
        focus() { document.activeElement = this; }
        get isConnected() { return flags.attached; }
        matches(selector) {
            assert.equal(selector, ':disabled');
            return this.disabled || flags.fieldsetDisabled;
        }
        closest(selector) {
            assert.equal(selector, '[inert], [aria-hidden="true" i]');
            return flags.inertAncestor || flags.hiddenAncestor ? actions : null;
        }
        getClientRects() { return visibleButton && !this.hidden && !actions.hidden ? [{}] : []; }
    }
    const actions = new Element();
    const button = new Element();
    const guide = new Element();
    const status = new Element();
    button.hidden = button.disabled = true;
    actions.contains = (el) => el === button || el === guide || el === actions;
    const root = { querySelector: (s) => ({
        '[data-pwa-actions]': actions, '[data-pwa-button]': button,
        '[data-pwa-guide]': guide, '[data-pwa-status]': missing ? null : status,
    }[s]) };
    button.parentElement = actions;
    actions.parentElement = root;
    win.MutationObserver = class {
        constructor(callback) { this.callback = callback; this.targets = new Set(); }
        observe(node) { this.targets.add(node); watches.add(this); }
        disconnect() { this.targets.clear(); watches.delete(this); }
    };
    function changeAncestor(name, value, { notify = true } = {}) {
        flags[name] = value;
        if (notify) {
            for (const watch of [...watches]) {
                if (watch.targets.has(actions)) watch.callback();
            }
        }
    }
    document.querySelector = () => publicPage ? null : root;
    win.isSecureContext = secure;
    win.matchMedia = (query) => {
        assert.equal(query, '(display-mode: standalone)');
        return media;
    };
    win.getComputedStyle = () => ({ visibility: cssVisibility });
    vm.runInNewContext(source, { document, window: win, navigator: { standalone: apple } });
    return { win, media, document, actions, button, guide, status, changeAncestor };
}

function advertise(win, prompt = () => Promise.resolve({ outcome: 'accepted' }),
    { cancelable = true, result } = {}) {
    const event = new Event('beforeinstallprompt', { cancelable });
    event.prompt = prompt;
    if (result) event.userChoice = result;
    win.dispatchEvent(event);
    return event;
}
function click(button) {
    button.dispatchEvent(new Event('click'));
}
function pending() {
    let resolve;
    return { promise: new Promise((finish) => { resolve = finish; }), resolve };
}

test('Blade: cabinet native controls and manual help are available without JS', () => {
    assert.match(blade, /<button type="button" data-pwa-button hidden disabled/);
    assert.match(blade, /<details data-pwa-guide>[\s\S]*<summary[\s\S]*Safari/);
    assert.match(blade, /role="status" tabindex="-1"/);
    assert.match(blade, /<script src="\/js\/pwa-install-controls\.js" defer>/);
    assert.doesNotMatch(blade, /@props|@auth|route\('/);
});

test('Blade keyboard order: focused status is before the actions and reachable help', () => {
    const [cabinet] = blade.split(/^@else$/m);
    // After dismissal the button is hidden. The first sequential target after
    // the programmatically focused status must then be the native summary.
    const order = /<div data-pwa-install>\s*<p data-pwa-status role="status" tabindex="-1"[^>]*><\/p>\s*<div data-pwa-actions[^>]*>\s*<button type="button" data-pwa-button hidden disabled[^>]*>[\s\S]*?<\/button>\s*<details data-pwa-guide>\s*<summary\b/;
    assert.match(cabinet, order);
});

test('no event: button unavailable; manual instructions remain available', () => {
    const m = model();
    assert.equal(m.button.hidden, true);
    assert.equal(m.button.disabled, true);
    assert.equal(m.actions.hidden, false);
    assert.equal(m.guide.open, false);
});

test('native fallback is preserved on public page, insecure context, hidden/missing UI or noncancelable event', () => {
    for (const flags of [
        { publicPage: true }, { secure: false }, { visibleButton: false }, { cssVisibility: 'hidden' },
        { visibilityState: 'hidden' }, { missing: true },
    ]) {
        const m = model(flags);
        assert.equal(advertise(m.win).defaultPrevented, false, JSON.stringify(flags));
        assert.equal(m.button.hidden, true);
    }
    const m = model();
    assert.equal(advertise(m.win, undefined, { cancelable: false }).defaultPrevented, false);
    assert.equal(m.button.hidden, true);
    assert.equal(advertise(m.win, null).defaultPrevented, false);
});

test('connected interactive button can intercept; inert, aria-hidden and disabled ancestor cases cannot', () => {
    for (const flags of [{ inertAncestor: true }, { hiddenAncestor: true }, { fieldsetDisabled: true },
        { attached: false }]) {
        const m = model(flags);
        // Each blocked case still has a box unless the controller hides it.
        m.button.hidden = m.button.disabled = false;
        assert.equal(m.button.getClientRects().length, 1);
        assert.equal(advertise(m.win).defaultPrevented, false, JSON.stringify(flags));
        assert.equal(m.button.hidden, true);
    }
    const m = model();
    assert.equal(advertise(m.win).defaultPrevented, true);
    assert.equal(m.button.hidden, false);
});

test('a captured offer is discarded when an ancestor becomes unavailable and does not reappear', async () => {
    const m = model();
    let calls = 0;
    const prompt = () => { calls++; return Promise.resolve({ outcome: 'accepted' }); };
    assert.equal(advertise(m.win, prompt).defaultPrevented, true);
    m.changeAncestor('inertAncestor', true);
    assert.equal(m.button.hidden, true);
    m.changeAncestor('inertAncestor', false);
    assert.equal(m.button.hidden, true);
    click(m.button);
    assert.equal(calls, 0);
    assert.equal(advertise(m.win, prompt).defaultPrevented, true);
    click(m.button);
    await settle();
    assert.equal(calls, 1);
});

test('interaction guard refuses an old prompt before an observer has delivered a change', () => {
    const m = model();
    let calls = 0;
    advertise(m.win, () => { calls++; });
    m.changeAncestor('fieldsetDisabled', true, { notify: false });
    click(m.button);
    m.changeAncestor('fieldsetDisabled', false);
    assert.equal(calls, 0);
    assert.equal(m.button.hidden, true);
});

test('native prompt starts synchronously from click, once; accepted is not appinstalled', async () => {
    const m = model();
    const choice = pending();
    let calls = 0;
    assert.equal(advertise(m.win, () => { calls++; return choice.promise; }).defaultPrevented, true);
    assert.equal(m.button.hidden, false);
    assert.equal(m.button.disabled, false);
    m.button.focus();
    click(m.button);
    assert.equal(calls, 1);
    assert.equal(m.document.activeElement, m.status);
    assert.equal(m.button.hidden, true);
    click(m.button);
    assert.equal(calls, 1);
    assert.equal(advertise(m.win).defaultPrevented, false);
    choice.resolve({ outcome: 'accepted' });
    await settle();
    assert.match(m.status.textContent, /Запрос принят/);
    assert.doesNotMatch(m.status.textContent, /подтвердил установку/);
    assert.equal(m.actions.hidden, false);
});

test('legacy userChoice and cancellation: guide opens; fresh event enables one more click', async () => {
    const m = model();
    let calls = 0;
    assert.equal(advertise(m.win, () => { calls++; }, {
        result: Promise.resolve({ outcome: 'dismissed' }),
    }).defaultPrevented, true);
    click(m.button);
    await settle();
    assert.equal(m.guide.open, true);
    assert.match(m.status.textContent, /закрыли запрос/);
    assert.equal(m.button.hidden, true);
    assert.equal(advertise(m.win, () => { calls++; return Promise.resolve({ outcome: 'accepted' }); }).defaultPrevented, true);
    click(m.button);
    await settle();
    assert.equal(calls, 2);
});

test('reject and synchronous throw both keep manual help and never claim completion', async () => {
    for (const prompt of [() => Promise.reject(new Error('fixture')), () => { throw new Error('fixture'); }]) {
        const m = model();
        advertise(m.win, prompt);
        m.button.focus();
        click(m.button);
        await settle();
        assert.equal(m.guide.open, true);
        assert.equal(m.button.hidden, true);
        assert.equal(m.document.activeElement, m.status);
        assert.match(m.status.textContent, /Не удалось/);
    }
});

test('appinstalled wins against a late result and clears the UI', async () => {
    const m = model();
    const choice = pending();
    advertise(m.win, () => choice.promise);
    click(m.button);
    m.win.dispatchEvent(new Event('appinstalled'));
    choice.resolve({ outcome: 'dismissed' });
    await settle();
    assert.equal(m.actions.hidden, true);
    assert.equal(m.button.hidden, true);
    assert.equal(m.guide.open, false);
    assert.match(m.status.textContent, /подтвердил установку/);
    assert.equal(advertise(m.win).defaultPrevented, false);
});

test('native browser installation also withdraws guide without a click', () => {
    const m = model();
    m.guide.focus();
    m.win.dispatchEvent(new Event('appinstalled'));
    assert.equal(m.actions.hidden, true);
    assert.equal(m.document.activeElement, m.status);
});

test('already standalone at load or iOS legacy standalone does not prompt', () => {
    for (const flags of [{ standalone: true }, { apple: true }]) {
        const m = model(flags);
        assert.equal(m.actions.hidden, true);
        assert.equal(m.button.hidden, true);
        assert.equal(advertise(m.win).defaultPrevented, false);
        assert.equal(m.status.textContent, '');
    }
});

test('display-mode changes and restored history discard a stale prompt', () => {
    const m = model();
    advertise(m.win);
    m.button.focus();
    m.media.matches = true;
    m.media.dispatchEvent(new Event('change'));
    assert.equal(m.actions.hidden, true);
    assert.equal(m.document.activeElement, m.status);
    m.media.matches = false;
    m.media.dispatchEvent(new Event('change'));
    assert.equal(m.actions.hidden, false);
    assert.equal(m.button.hidden, true);
    advertise(m.win);
    const back = new Event('pageshow');
    back.persisted = true;
    m.win.dispatchEvent(back);
    assert.equal(m.button.hidden, true);
    assert.equal(m.actions.hidden, false);
});
