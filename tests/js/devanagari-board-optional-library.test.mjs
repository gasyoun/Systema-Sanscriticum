import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const actual = readFileSync(new URL('../../resources/js/devanagari-board.js', import.meta.url), 'utf8');
// Only module imports are replaced by test doubles. Execute the entire entry body.
const source = actual.replace(/^import .*;\n/gm, '').replace("import('@excalidraw/excalidraw')", 'loadExcalidraw()');

async function fixture(library, scene = 'healthy') {
    const calls = [];
    let rendered = null;
    let alert = null;
    const mount = {
        dataset: { sceneUrl: '/fixture/scene', saveUrl: '/fixture/save', libraryUrl: '/fixture/library' },
        replaceChildren(node) { alert = node; },
    };
    const document = {
        getElementById(id) {
            assert.equal(id, 'devanagari-board-root');
            return mount;
        },
        createElement(tag) {
            return { tag, attributes: {}, setAttribute(name, val) { this.attributes[name] = val; } };
        },
    };
    const scenePayload = {
        scene: { elements: [{ id: 'synthetic-element' }], appState: { viewBackgroundColor: '#abcdef' } },
    };
    const libraryPayload = { libraryItems: [{ id: 'synthetic-stencil' }] };
    const fetch = (url, options) => {
        calls.push({ url, method: options?.method ?? 'GET' });
        assert.notEqual(url, '/fixture/save', 'test never saves or changes a board');
        const kind = url === '/fixture/scene' ? scene : library;
        if (kind === 'network') return Promise.reject(new Error('synthetic unavailable'));
        return Promise.resolve({
            ok: kind !== 'http',
            status: kind === 'http' ? 503 : 200,
            json() {
                if (kind === 'json') return Promise.reject(new Error('synthetic invalid JSON'));
                if (url === '/fixture/scene') return Promise.resolve(scenePayload);
                return Promise.resolve(kind === 'null' ? null :
                    kind === 'malformed' ? { libraryItems: {} } : libraryPayload);
            },
        });
    };
    const createRoot = (target) => {
        assert.equal(target, mount);
        return { render(element) { rendered = element; } };
    };
    const createElement = (_component, props) => props;
    new Function('document', 'fetch', 'createRoot', 'createElement', 'loadExcalidraw', 'window', source)(
        document, fetch, createRoot, createElement,
        () => Promise.resolve({ Excalidraw: {} }), {},
    );
    // All promises are local and already resolved/rejected, with no network or timers.
    for (let i = 0; i < 20; i++) await Promise.resolve();
    assert.deepEqual(calls, [
        { url: '/fixture/library', method: 'GET' },
        { url: '/fixture/scene', method: 'GET' },
    ]);
    return { rendered, alert, scenePayload, libraryPayload };
}

test('healthy board keeps its scene, background and available stencil library', async () => {
    const f = await fixture('healthy');
    assert.equal(f.alert, null);
    assert.deepEqual(f.rendered.initialData.elements, f.scenePayload.scene.elements);
    assert.equal(f.rendered.initialData.appState.viewBackgroundColor, '#abcdef');
    assert.deepEqual(f.rendered.initialData.libraryItems, f.libraryPayload.libraryItems);
});

test('unavailable or malformed optional stencil library never hides a successfully loaded scene', async () => {
    for (const kind of ['http', 'network', 'json', 'null', 'malformed']) {
        const f = await fixture(kind);
        assert.equal(f.alert, null, kind);
        assert.ok(f.rendered, kind);
        assert.deepEqual(f.rendered.initialData.elements, f.scenePayload.scene.elements, kind);
        assert.equal(f.rendered.initialData.appState.viewBackgroundColor, '#abcdef', kind);
        assert.deepEqual(f.rendered.initialData.libraryItems, [], kind);
    }
});

test('unavailable scene still shows alert and does not render an empty board', async () => {
    for (const kind of ['network', 'http', 'json']) {
        const f = await fixture('healthy', kind);
        assert.equal(f.rendered, null, kind);
        assert.equal(f.alert.attributes.role, 'alert', kind);
        assert.match(f.alert.textContent, /Доска прописи не загрузилась/, kind);
    }
});
