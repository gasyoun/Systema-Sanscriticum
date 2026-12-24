import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { createContext, runInContext } from 'node:vm';
import { createServer } from 'node:http';
import { once } from 'node:events';

const roots = readFileSync(new URL('../../public/lila/roots/data.js', import.meta.url), 'utf8');
const locale = readFileSync(new URL('../../public/lila/locale.js', import.meta.url), 'utf8');
const pages = [
    ['/lila/roots/ru-faces/', 25, /Соедините русский перевод/, /Match each root/],
    ['/lila/match/kochergina-l1/', 20, /Соедините санскритское слово/, /Match each Sanskrit word/],
];

for (const [path, count, ru, en] of pages) {
    const html = readFileSync(new URL('../../public' + path + 'index.html', import.meta.url), 'utf8');
    test(path + ' renders when optional locale is unavailable and preserves healthy locales', async () => {
        const server = createServer((req, res) => req.url === path && req.method === 'GET'
            ? res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(html)
            : res.writeHead(404).end());
        server.listen(0, '127.0.0.1');
        await once(server, 'listening');
        let page;
        try {
            const response = await fetch('http://127.0.0.1:' + server.address().port + path);
            assert.equal(response.status, 200);
            page = await response.text();
        } finally {
            await new Promise(resolve => server.close(resolve));
        }
        const bootstrap = page.match(/<script>([\s\S]*?)<\/script>/i);
        assert.ok(bootstrap);
        function mount(language) {
            const toggle = { children: [], appendChild(el) { this.children.push(el); } };
            const elements = { 'pg-h1': {}, 'pg-about': {}, 'locale-toggle': toggle, app: {} };
            let config;
            const context = createContext({
                document: {
                    getElementById: id => elements[id],
                    createElement: () => ({ setAttribute() {}, addEventListener() {} }),
                },
                localStorage: { getItem: () => language },
                MatchExercise: { mount(root, options) { assert.equal(root, elements.app); config = options; } },
            });
            const createElement = context.document.createElement;
            context.document.createElement = tag => Object.assign(createElement(), {
                tag, attributes: {},
                setAttribute(name, value) { this.attributes[name] = value; },
            });
            context.window = context;
            runInContext(roots, context);
            if (language !== null) runInContext(locale, context);
            runInContext(bootstrap[1], context);
            assert.equal(config.pairs.length, count);
            const buttons = toggle.children.filter(child => child.tag === 'button');
            const statuses = toggle.children.filter(child => child.attributes.role === 'status');
            assert.deepEqual(buttons.map(button => button.textContent), language === null ? [] : ['RU', 'EN']);
            assert.equal(statuses.length, language === null ? 0 : 1);
            assert.equal(toggle.children.length, language === null ? 0 : 3);
            if (language !== null) {
                assert.equal(statuses[0].hidden, true);
                assert.deepEqual(buttons.map(button => button.attributes['aria-pressed']), [
                    language === 'ru' ? 'true' : 'false',
                    language === 'en' ? 'true' : 'false',
                ]);
            }
            return JSON.parse(JSON.stringify(config));
        }
        const russian = mount('ru');
        const english = mount('en');
        const missing = mount(null);
        assert.match(russian.task, ru);
        assert.match(english.task, en);
        assert.deepEqual(missing, russian);
        assert.deepEqual(english.pairs, russian.pairs);
        if (count === 25) assert.equal(missing.acceptIdenticalLeftText, true);
    });
}
