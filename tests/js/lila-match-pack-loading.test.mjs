import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { createContext, runInContext } from 'node:vm';
import { createServer } from 'node:http';
import { once } from 'node:events';

for (const [slug, count] of [['ru-sa-pairs-short', 6], ['ru-sa-sentences', 9], ['verb-roots', 11]]) {
    test(slug + ' preserves its pairs and offers retry if the engine is unavailable', async () => {
        const path = '/lila/match/' + slug + '/';
        const source = readFileSync(new URL('../../public' + path + 'index.html', import.meta.url), 'utf8');
        const server = createServer((req, res) => req.url === path && req.method === 'GET'
            ? res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(source)
            : res.writeHead(404).end());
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
        const script = html.match(/<script>([\s\S]*?)<\/script>/i);
        assert.ok(script);
        for (const available of [true, false]) {
            const elements = {
                app: {},
                'match-load-status': { hidden: true },
                'match-retry': { hidden: true, addEventListener(type, cb) { assert.equal(type, 'click'); this.click = cb; } },
            };
            let config;
            let reloads = 0;
            const context = createContext({
                document: { getElementById: id => elements[id] },
                location: { reload() { reloads++; } },
                MatchExercise: available ? { mount(root, options) { assert.equal(root, elements.app); config = options; } } : undefined,
            });
            context.window = context;
            runInContext(script[1], context);
            if (available) {
                assert.equal(config.pairs.length, count);
                assert.equal(elements['match-retry'].hidden, true);
            } else {
                assert.equal(config, undefined);
                assert.equal(elements['match-load-status'].hidden, false);
                assert.match(elements['match-load-status'].textContent, /Не удалось загрузить карточки/);
                assert.equal(elements['match-retry'].hidden, false);
                elements['match-retry'].click();
                assert.equal(reloads, 1);
            }
        }
        assert.match(html, /<noscript>[\s\S]*?включите JavaScript/i);
    });
}
