import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { createContext, runInContext } from 'node:vm';
import { createServer } from 'node:http';
import { once } from 'node:events';

const path = '/lila/ligatures/twins/';
const page = readFileSync(new URL('../../public' + path + 'index.html', import.meta.url), 'utf8');
const data = readFileSync(new URL('../../public' + path + 'data.js', import.meta.url), 'utf8');

test('twins keep paired board rules and provide retry when loading fails', async () => {
    const server = createServer((request, response) => request.url === path && request.method === 'GET'
        ? response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(page)
        : response.writeHead(404).end());
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    let html;
    try {
        const response = await fetch('http://127.0.0.1:' + server.address().port + path);
        assert.equal(response.status, 200);
        html = await response.text();
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
    const bootstrap = html.match(/<script>([\s\S]*?)<\/script>/i);
    assert.ok(bootstrap);
    function run(mode) {
        const elements = {
            app: {},
            'ligatures-load-status': { hidden: true },
            'ligatures-retry': {
                hidden: true, addEventListener(type, cb) { assert.equal(type, 'click'); this.click = cb; },
            },
        };
        let config;
        let reloads = 0;
        const context = createContext({
            document: { getElementById: id => elements[id] },
            location: { reload() { reloads++; } },
            MatchExercise: mode === 'no-engine' ? undefined : {
                mount(root, options) { assert.equal(root, elements.app); config = options; },
            },
        });
        context.window = context;
        if (mode !== 'no-data') runInContext(data, context);
        if (mode === 'empty') context.TWINS_PAIRS = [];
        if (mode === 'no-board-count') context.TWINS_BOARD_GROUPS = undefined;
        runInContext(bootstrap[1], context);
        if (mode === 'healthy' || mode === 'no-board-count') {
            assert.equal(config.pairs.length, 20);
            assert.equal(config.perRound, undefined);
            assert.equal(elements['ligatures-retry'].hidden, true);
            return JSON.parse(JSON.stringify(config));
        }
        assert.equal(config, undefined);
        assert.equal(elements['ligatures-load-status'].hidden, false);
        assert.match(elements['ligatures-load-status'].textContent, /Не удалось загрузить карточки/);
        assert.equal(elements['ligatures-retry'].hidden, false);
        elements['ligatures-retry'].click();
        assert.equal(reloads, 1);
    }
    const healthy = run('healthy');
    assert.deepEqual(run('no-board-count'), healthy);
    for (const mode of ['no-data', 'no-engine', 'empty']) run(mode);
    assert.match(html, /<noscript>[\s\S]*?включите JavaScript/);
});

test('twins keep both distinct members of each selected group', () => {
    const group = n => ({
        a: { devanagari: 'left-a-' + n, iast: 'right-a-' + n, rank: n * 2 - 1 },
        b: { devanagari: 'left-b-' + n, iast: 'right-b-' + n, rank: n * 2 },
    });
    const groups = [group(1), group(2), group(3)];
    const app = {};
    let config;
    const context = createContext({
        document: { getElementById: () => app },
        TWINS_PAIRS: groups,
        TWINS_BOARD_GROUPS: 2,
        MatchExercise: { mount(root, options) { assert.equal(root, app); config = options; } },
    });
    context.window = context;
    runInContext(page.match(/<script>([\s\S]*?)<\/script>/i)[1], context);
    assert.deepEqual(JSON.parse(JSON.stringify(config.pairs)), [
        { left: { text: 'left-a-1' }, right: { text: 'right-a-1', hint: 'ранг 1' } },
        { left: { text: 'left-b-1' }, right: { text: 'right-b-1', hint: 'ранг 2' } },
        { left: { text: 'left-a-2' }, right: { text: 'right-a-2', hint: 'ранг 3' } },
        { left: { text: 'left-b-2' }, right: { text: 'right-b-2', hint: 'ранг 4' } },
    ]);
    assert.equal(config.perRound, undefined);
});
