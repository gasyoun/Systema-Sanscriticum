import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../resources/js/devanagari-board.js', import.meta.url), 'utf8')
    .replace(/^import .* from '(?:react-dom\/client|react)';$/gm, '')
    .replace("import('@excalidraw/excalidraw')", 'loadExcalidraw()');
const settle = () => new Promise(setImmediate);

async function board() {
    const mount = { dataset: { sceneUrl: '/scene', saveUrl: '/save', libraryUrl: '/letters' } };
    const listeners = {};
    const window = { addEventListener(type, fn) { listeners[type] = fn; } };
    const writes = [];
    const messages = [];
    let retry, timer, props, elements = [];
    const status = {
        set textContent(value) { messages.push(value); retry = undefined; },
        append(button) { retry = button; },
    };
    runInNewContext(source, {
        window, clearTimeout() { timer = undefined; }, setTimeout(fn) { timer = fn; return 1; },
        createRoot: () => ({ render(element) { props = element; } }),
        createElement: (_, attributes) => attributes,
        loadExcalidraw: async () => ({ Excalidraw: Symbol() }),
        document: {
            getElementById: (id) => id === 'devanagari-board-root' ? mount : status,
            querySelector: () => ({ content: 'synthetic-csrf' }),
            createElement: (tag) => {
                assert.equal(tag, 'button');
                return { addEventListener(type, fn) { assert.equal(type, 'click'); this.click = fn; } };
            },
        },
        fetch(url, opts) {
            if (url === '/letters' || url === '/scene') {
                return Promise.resolve({ ok: true, json: async () => url === '/scene' ? { scene: null } : { libraryItems: [] } });
            }
            assert.equal(url, '/save');
            assert.equal(opts.method, 'PUT');
            return new Promise((resolve, reject) => writes.push({ scene: JSON.parse(opts.body).scene, resolve, reject }));
        },
    });
    await settle();
    props.excalidrawAPI({ getSceneElements: () => elements, getAppState: () => ({ viewBackgroundColor: '#ffffff' }) });
    return {
        writes, messages,
        draw(id) { elements = [...elements, { id }]; props.onChange(); },
        fireDebounce() { assert.equal(typeof timer, 'function'); const fn = timer; timer = undefined; fn(); },
        async ack(index, packet = { saved: true }) {
            writes[index].resolve({ ok: true, json: async () => packet });
            await settle();
        },
        async fail(index) { writes[index].reject(new Error('simulated temporary outage')); await settle(); },
        retry() { assert.ok(retry?.click, 'failed scene can be retried without another stroke'); retry.click(); },
        tryLeaving() {
            let prevented = false;
            const event = { preventDefault() { prevented = true; }, returnValue: undefined };
            listeners.beforeunload(event);
            return prevented;
        },
    };
}

test('the same handwriting can be retried without a new stroke after a temporary network error', async () => {
    const b = await board();
    assert.equal(b.tryLeaving(), false);
    b.draw('first');
    b.fireDebounce();
    await b.fail(0);
    assert.equal(b.writes.length, 1, 'no automatic retry loop');
    b.retry();
    assert.equal(b.writes.length, 2);
    assert.deepEqual(b.writes[1].scene, b.writes[0].scene);
    assert.equal(b.tryLeaving(), true, 'pending retry is not yet a saved board');
    await b.ack(1);
    assert.equal(b.tryLeaving(), false);
    assert.match(b.messages.at(-1), /Сохранено/u);
});

test('a late response cannot mark a newer drawing saved or send competing writes when leaving', async () => {
    const b = await board();
    b.draw('first');
    b.fireDebounce();
    b.draw('second');
    assert.equal(b.tryLeaving(), true);
    assert.equal(b.writes.length, 1);
    await b.ack(0);
    assert.equal(b.writes.length, 2);
    assert.deepEqual(b.writes[1].scene.elements, [{ id: 'first' }, { id: 'second' }]);
    assert.ok(!b.messages.some((m) => /Сохранено/u.test(m)));
    assert.equal(b.tryLeaving(), true);
    await b.ack(1);
    assert.match(b.messages.at(-1), /Сохранено/u);
    assert.equal(b.tryLeaving(), false);
});

test('a 2xx reply without the save acknowledgement leaves the drawing unsaved', async () => {
    const b = await board();
    b.draw('only');
    b.fireDebounce();
    await b.ack(0, { saved: false });
    assert.ok(!b.messages.some((m) => /Сохранено/u.test(m)));
    assert.equal(b.tryLeaving(), true);
});
