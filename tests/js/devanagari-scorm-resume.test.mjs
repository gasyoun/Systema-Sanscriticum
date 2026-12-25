import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const wrapper = readFileSync(new URL('../../public/interactive/devanagari-de7107/scorm.js', import.meta.url), 'utf8');
const app = readFileSync(new URL('../../public/interactive/devanagari-de7107/app.js', import.meta.url), 'utf8');
const persistence = app.slice(app.indexOf('var LS_KEY ='), app.indexOf('/* ---------- роутер'));
const remoteState = { modules: { 0: { done: true } }, scores: { fixture: 75 }, hw: { fixture: [true, false] }, final: null };

function fixture({ adapter = 'ready', local = null } = {}) {
    const docEvents = {};
    const winEvents = {};
    const calls = [];
    let saved = JSON.stringify(remoteState);
    let loaded = false;
    const api = {
        LMSInitialize() {
            calls.push('initialize');
            return adapter === 'not-ready' && !loaded ? 'false' : 'true';
        },
        LMSGetValue(key) { calls.push(key); return key === 'cmi.suspend_data' ? saved : 'incomplete'; },
        LMSSetValue(key, value) { if (key === 'cmi.suspend_data') saved = value; return 'true'; },
        LMSCommit() { return 'true'; },
        LMSFinish() { return 'true'; },
    };
    const register = (map) => (type, handler) => { (map[type] ??= []).push(handler); };
    const window = { addEventListener: register(winEvents) };
    window.parent = window;
    if (adapter === 'ready' || adapter === 'not-ready') window.API = api;
    const context = {
        document: { addEventListener: register(docEvents) },
        window,
        location: { hash: '#/m/1' },
        localStorage: {
            getItem() { return local; },
            setItem(_key, value) { local = value; },
        },
    };

    // The real wrapper is loaded before app.js's course-start handler.
    runInNewContext(wrapper, context);
    runInNewContext(persistence + '\ndocument.addEventListener("DOMContentLoaded", loadState);', context);
    for (const handler of docEvents.DOMContentLoaded ?? []) handler();
    if (adapter === 'late') window.API = api;
    loaded = true;
    for (const handler of winEvents.load ?? []) handler();

    return {
        calls,
        read() { return JSON.parse(runInNewContext('JSON.stringify(state)', context)); },
        markModule() { runInNewContext('modState(1).done = true; saveState();', context); },
        remote() { return JSON.parse(saved); },
        local() { return JSON.parse(local); },
    };
}

test('fresh LMS session restores earlier work before the next module can overwrite it', () => {
    const f = fixture();
    assert.deepEqual(f.read(), remoteState);
    f.markModule();
    const expected = { ...remoteState, modules: { ...remoteState.modules, 1: { done: true } } };
    assert.deepEqual(f.local(), expected);
    assert.deepEqual(f.remote(), expected);
    assert.equal(f.calls.filter((call) => call === 'initialize').length, 1);
});

test('existing local course state still takes priority over an LMS snapshot', () => {
    const local = { modules: { 2: { done: true } }, scores: {}, hw: {}, final: null };
    const f = fixture({ local: JSON.stringify(local) });
    assert.deepEqual(f.read(), local);
    f.markModule();
    const expected = { ...local, modules: { ...local.modules, 1: { done: true } } };
    assert.deepEqual(f.remote(), expected);
    assert.equal(f.calls.includes('cmi.suspend_data'), false);
});

test('late LMS adapter and standalone sessions still accept subsequent course progress', () => {
    const local = { modules: { 0: { done: true } }, scores: {}, hw: {}, final: null };
    for (const adapter of ['late', 'not-ready', 'absent']) {
        const f = fixture({ adapter, local: JSON.stringify(local) });
        assert.deepEqual(f.read(), local);
        f.markModule();
        const expected = { ...local, modules: { ...local.modules, 1: { done: true } } };
        assert.deepEqual(f.local(), expected);
        if (adapter !== 'absent') {
            assert.deepEqual(f.remote(), expected);
            const initializes = f.calls.filter((call) => call === 'initialize').length;
            assert.ok(initializes >= 1 && initializes <= (adapter === 'not-ready' ? 2 : 1));
        } else {
            assert.deepEqual(f.remote(), remoteState);
            assert.deepEqual(f.calls, []);
        }
    }
});
