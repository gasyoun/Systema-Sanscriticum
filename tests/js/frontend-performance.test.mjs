import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';
import test from 'node:test';

const read = (file) => readFileSync(new URL('../../' + file, import.meta.url), 'utf8');
const tick = () => new Promise((resolve) => setImmediate(resolve));

test('mindmap waits for viewport, then renders exactly once', async () => {
    const { near, node, script, calls } = mindmap();
    assert.equal(calls.add, 0);
    near(false);
    assert.equal(calls.add, 0);
    near(true);
    near(true);
    script.onload();
    await tick();
    assert.equal(calls.add, 1);
    assert.equal(calls.render, 1);
    assert.equal(node.innerHTML, '<svg/>');
});

test('failed Mermaid fetch or rendering keeps the source visible', async () => {
    for (const fetchFails of [true, false]) {
        const { near, node, script } = mindmap({ failRender: !fetchFails });
        near(true);
        if (fetchFails) script.onerror();
        else script.onload();
        await tick();
        assert.equal(node.innerHTML, 'mindmap\n  root');
    }
});

function mindmap({ failRender = false } = {}) {
    let observe;
    let active = true;
    const calls = { add: 0, render: 0 };
    const script = {};
    const node = {
        dataset: { mermaidSrc: '/vendor/mermaid/mermaid.min.js' },
        textContent: 'mindmap\n  root', innerHTML: 'mindmap\n  root', isConnected: true,
    };
    class Observer {
        constructor(callback) { observe = callback; }
        observe(target) { assert.equal(target, node); }
        disconnect() { active = false; }
    }
    runInNewContext(read('resources/js/lesson-mindmap.js'), {
        window: {
            IntersectionObserver: Observer,
            mermaid: {
                initialize: (options) => assert.equal(options.startOnLoad, false),
                async render() {
                    calls.render++;
                    if (failRender) throw Error('bad diagram');
                    return { svg: '<svg/>' };
                },
            },
        },
        IntersectionObserver: Observer,
        document: {
            head: { append: () => { calls.add++; } },
            querySelector: () => node,
            createElement: () => script,
        },
    });
    return { near: (isIntersecting) => active && observe([{ isIntersecting }]), node, script, calls };
}

test('lead form guard remains the only common bootstrap listener', () => {
    let handler;
    let restore;
    let now = 10000;
    class Form {
        action = 'https://example.test/leads/store';
        button = { innerHTML: 'Отправить', disabled: false };
        querySelector() { return this.button; }
    }
    runInNewContext(read('resources/js/bootstrap.js'), {
        Date: { now: () => now },
        document: { addEventListener(name, fn, capture) {
            assert.equal(name, 'submit');
            assert.equal(capture, true);
            handler = fn;
        } },
        HTMLFormElement: Form,
        setTimeout: (callback, delay) => { assert.equal(delay, 5000); restore = callback; },
    });
    const target = new Form();
    let blocked = 0;
    const event = { target, preventDefault: () => { blocked++; } };
    handler(event);
    assert.equal(target.button.disabled, true);
    handler(event);
    assert.equal(blocked, 1);
    restore();
    assert.equal(target.button.innerHTML, 'Отправить');
    now += 5001;
    handler(event);
    assert.equal(blocked, 1);
});

test('chat polls during delayed transport and resumes after disconnect', async () => {
    const source = read('resources/views/partials/support-chat-widget.blade.php');
    const operations = source.slice(source.indexOf('    function subscribeLive()'), source.indexOf('    // Presence-beacon:'));
    let activeTimers = new Set();
    let nextTimer = 0;
    let loads = 0;
    let stop = 0;
    let setStatus;
    let settle;
    const pending = new Promise((resolve) => { settle = resolve; });
    const ctx = {
        window: { loadSupportChatTransport: () => { loads++; return pending; } },
        setInterval(fn, delay) {
            assert.equal(delay, 12000);
            activeTimers.add(++nextTimer);
            return nextTimer;
        },
        clearInterval(id) { activeTimers.delete(id); },
        conversationId: 7, subscriptionId: null, unsubscribe: null,
        subscribed: false, isOpen: true, pollTimer: null,
    };
    runInNewContext(operations, ctx);
    ctx.subscribeLive();
    ctx.subscribeLive();
    assert.equal(loads, 1);
    assert.equal(activeTimers.size, 1);
    settle({ subscribe(id, _setMessage, onStatus) {
        assert.equal(id, 7);
        setStatus = onStatus;
        return () => { stop++; };
    } });
    await tick();
    assert.equal(activeTimers.size, 1);
    setStatus(true);
    assert.equal(activeTimers.size, 0);
    setStatus(false);
    assert.equal(activeTimers.size, 1);
    const previousStatus = setStatus;
    ctx.conversationId = 8;
    ctx.window.loadSupportChatTransport = async () => ({ subscribe() {} });
    ctx.subscribeLive();
    previousStatus(true);
    await tick();
    assert.equal(stop, 1);
    assert.equal(activeTimers.size, 1);
});

test('missing chat transport falls back to one polling timer', () => {
    const source = read('resources/views/partials/support-chat-widget.blade.php');
    const operations = source.slice(source.indexOf('    function subscribeLive()'), source.indexOf('    // Presence-beacon:'));
    let calls = 0;
    const ctx = {
        window: {}, isOpen: true, subscribed: false, pollTimer: null,
        conversationId: 7, subscriptionId: null,
        setInterval: () => ++calls,
    };
    runInNewContext(operations, ctx);
    ctx.subscribeLive();
    ctx.startPolling();
    ctx.startPolling();
    assert.equal(calls, 1);
});
