import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../resources/js/devanagari-board.js', import.meta.url), 'utf8')
    .replace(/^import .* from '(?:react-dom\/client|react)';$/gm, '')
    .replace("import('@excalidraw/excalidraw')", 'loadExcalidraw()');

async function loadBoard({ status = 200, scene = null, reject = false } = {}) {
    const mount = {
        dataset: { sceneUrl: '/scene', saveUrl: '/save', libraryUrl: '/library' },
        children: [],
        replaceChildren(...children) { this.children = children; },
    };
    const calls = [];
    let rendered;
    runInNewContext(source, {
        document: {
            getElementById: () => mount,
            createElement: (tag) => ({ tag, textContent: '', setAttribute(name, value) { this[name] = value; } }),
        },
        fetch: async (url, options) => {
            calls.push([url, options?.method ?? 'GET']);
            if (url === '/library') return { ok: true, json: async () => ({ libraryItems: [] }) };
            assert.equal(url, '/scene');
            if (reject) throw new Error('network unavailable');
            return { status, ok: status === 200, json: async () => ({ scene }) };
        },
        createRoot: () => ({ render(element) { rendered = element; } }),
        createElement: (_, props) => props,
        loadExcalidraw: async () => ({ Excalidraw: Symbol() }),
    });
    await new Promise(setImmediate);
    assert.deepEqual(calls, [['/library', 'GET'], ['/scene', 'GET']]);
    return { mount, rendered };
}

for (const scenario of [{ status: 503 }, { reject: true }]) {
    test(`unavailable scene does not open an empty board (${JSON.stringify(scenario)})`, async () => {
        const { mount, rendered } = await loadBoard(scenario);
        assert.equal(rendered, undefined);
        assert.equal(mount.children[0]?.role, 'alert');
        assert.match(mount.children[0].textContent, /Доска прописи не загрузилась.*Обновите страницу/u);
    });
}

test('successful empty and non-empty scenes still open the board', async () => {
    const elements = [{ id: 'existing-stroke' }];
    const empty = await loadBoard();
    assert.deepEqual(Array.from(empty.rendered.initialData.elements), []);
    const existing = await loadBoard({ scene: { elements } });
    assert.deepEqual(existing.rendered.initialData.elements, elements);
});

test('saved board background is restored, default white is retained for absent values', async () => {
    const elements = [{ id: 'existing-stroke' }];
    for (const [appState, expected] of [
        [{ viewBackgroundColor: '#fff4d8' }, '#fff4d8'],
        [{ viewBackgroundColor: '' }, '#ffffff'],
        [{ viewBackgroundColor: '   ' }, '#ffffff'],
        [{ viewBackgroundColor: null }, '#ffffff'],
        [undefined, '#ffffff'],
    ]) {
        const { rendered } = await loadBoard({ scene: { elements, appState } });
        assert.equal(rendered.initialData.appState.viewBackgroundColor, expected);
        assert.deepEqual(rendered.initialData.elements, elements);
    }
});
