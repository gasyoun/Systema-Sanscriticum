import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';
import test from 'node:test';

const read = (file) => readFileSync(new URL('../../' + file, import.meta.url), 'utf8');
const tick = () => new Promise((resolve) => setImmediate(resolve));

test('mindmap waits for viewport, then renders exactly once', async () => {
    const { near, node, scripts, calls } = mindmap();
    assert.equal(scripts.length, 0);
    near(false);
    assert.equal(scripts.length, 0);
    near(true);
    near(true);
    scripts[0].onload();
    await tick();
    assert.equal(scripts.length, 1);
    assert.equal(calls.render, 1);
    assert.equal(node.innerHTML, '<svg/>');
});

test('failed Mermaid fetch is retried once on demand while the source stays readable', async () => {
    const { near, node, scripts, calls, retryButton } = mindmap();
    near(true);
    scripts[0].onerror();
    await tick();

    assert.equal(node.innerHTML, 'mindmap\n  root');
    assert.equal(scripts.length, 1, 'no automatic refetch');
    const retry = retryButton();
    assert.equal(retry?.textContent, 'Повторить загрузку схемы');
    assert.equal(retry.type, 'button');
    assert.equal(scripts[0].removed, true);
    retry.click();
    retry.click();
    assert.equal(retry.attributes['aria-disabled'], 'true');
    assert.equal(scripts.length, 2, 'two activations share one pending attempt');
    assert.equal(node.innerHTML, 'mindmap\n  root');

    scripts[1].onload();
    await tick();
    assert.equal(node.innerHTML, '<svg/>');
    assert.equal(calls.render, 1);
    assert.equal(retry.removed, true);
});

test('failed Mermaid initialization does not keep a rejected engine promise', async () => {
    const { near, node, scripts, calls, retryButton } = mindmap({
        initialize(call) { if (call === 1) throw Error('engine unavailable'); },
    });
    near(true);
    scripts[0].onload();
    await tick();
    assert.equal(node.innerHTML, 'mindmap\n  root');
    const retry = retryButton();
    assert.ok(retry, 'initialization failure shows a retry button');
    retry.click();
    assert.equal(scripts.length, 2);
    scripts[1].onload();
    await tick();
    assert.equal(calls.initialize, 2);
    assert.equal(calls.render, 1);
    assert.equal(node.innerHTML, '<svg/>');
});

test('repeated render errors preserve the fallback and reuse the initialized engine', async () => {
    const { near, node, scripts, calls, retryButton } = mindmap({
        render(call) { if (call < 3) throw Error('renderer unavailable'); },
    });
    near(true);
    scripts[0].onload();
    await tick();
    assert.equal(node.innerHTML, 'mindmap\n  root');
    const retry = retryButton();
    assert.ok(retry, 'render failure shows a retry button');
    retry.click();
    retry.click();
    await tick();
    assert.equal(calls.render, 2, 'only one render for both activations');
    assert.equal(node.innerHTML, 'mindmap\n  root');
    assert.equal(retry.attributes['aria-disabled'], undefined, 'can try again after rejection');

    retry.click();
    await tick();
    assert.equal(scripts.length, 1, 'do not redownload an initialized engine');
    assert.equal(calls.render, 3);
    assert.equal(node.innerHTML, '<svg/>');
});

test('stalled Mermaid loading restores retry and ignores a late completion', async () => {
    const { near, node, scripts, calls, retryButton, expireTimers, pendingTimers } = mindmap();
    near(true);
    const completeOldRequest = scripts[0].onload;
    expireTimers();
    await tick();

    const retry = retryButton();
    assert.ok(retry, 'the stalled request makes a retry available');
    assert.equal(scripts[0].removed, true);
    assert.equal(node.innerHTML, 'mindmap\n  root');
    assert.equal(scripts.length, 1, 'a timeout never starts an automatic refetch');

    retry.click();
    assert.equal(scripts.length, 2);
    completeOldRequest();
    assert.equal(calls.initialize, 0, 'the timed-out request cannot initialize the engine');
    scripts[1].onload();
    await tick();
    assert.equal(node.innerHTML, '<svg/>');
    assert.equal(calls.render, 1);
    assert.equal(pendingTimers(), 0, 'a successful request cancels its timeout');
});

function mindmap({ initialize, render } = {}) {
    let observe;
    let active = true;
    const calls = { initialize: 0, render: 0 };
    const scripts = [];
    const elements = [];
    const timers = new Map();
    let nextTimer = 0;
    let content = 'mindmap\n  root';
    const node = {
        dataset: { mermaidSrc: '/vendor/mermaid/mermaid.min.js' },
        isConnected: true,
        get textContent() { return content; },
        set textContent(value) { content = value; },
        get innerHTML() { return content; },
        set innerHTML(value) { content = value; },
        after(...controls) { elements.push(...controls); },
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
                initialize(options) {
                    assert.equal(options.startOnLoad, false);
                    calls.initialize++;
                    initialize?.(calls.initialize);
                },
                async render(_id, source) {
                    assert.equal(source, 'mindmap\n  root');
                    calls.render++;
                    render?.(calls.render);
                    return { svg: '<svg/>' };
                },
            },
        },
        IntersectionObserver: Observer,
        setTimeout(callback, delay) {
            assert.equal(delay, 30_000);
            const id = ++nextTimer;
            timers.set(id, callback);
            return id;
        },
        clearTimeout(id) { timers.delete(id); },
        document: {
            head: { append: script => scripts.push(script) },
            querySelector: () => node,
            createElement(tag) {
                return {
                    tag,
                    attributes: {},
                    setAttribute(name, value) { this.attributes[name] = value; },
                    removeAttribute(name) { delete this.attributes[name]; },
                    addEventListener(event, callback) { this[event] = callback; },
                    remove() { this.removed = true; },
                };
            },
        },
    });
    return {
        near: (isIntersecting) => active && observe([{ isIntersecting }]),
        node,
        scripts,
        calls,
        retryButton: () => elements.find(element => element.tag === 'button'),
        expireTimers() {
            for (const [id, callback] of [...timers]) {
                timers.delete(id);
                callback();
            }
        },
        pendingTimers: () => timers.size,
    };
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
