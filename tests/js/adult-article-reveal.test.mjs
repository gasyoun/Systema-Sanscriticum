import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
import { createServer } from 'node:http';
import { once } from 'node:events';

const path = '/articles/sanskrit-for-adults.html';
const html = readFileSync(new URL('../../public' + path, import.meta.url), 'utf8');
const script = html.slice(html.lastIndexOf('<script>') + '<script>'.length, html.lastIndexOf('</script>'));

test('article content is visible by default and served intact', async () => {
    const server = createServer((req, res) => {
        if (req.method !== 'GET' || req.url !== path) return res.writeHead(404).end();
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(html);
    });
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    try {
        const response = await fetch('http://127.0.0.1:' + server.address().port + path);
        assert.equal(response.status, 200);
        const body = await response.text();
        assert.equal(body, html);
        assert.equal([...body.matchAll(/class="[^"]*\bfade-in\b[^"]*"/g)].length, 7);
        assert.equal(/(?:^|\n)\s*\.fade-in\s*\{[^}]*opacity:\s*0/s.test(body), false, 'Content must be visible without JS');
        assert.match(body, /\.reveal-ready \.fade-in\s*\{[^}]*opacity:\s*0/s);
    } finally {
        await new Promise(resolve => server.close(resolve));
    }
});

test('missing observer leaves content readable; normal scroll reveals all blocks and TOC runs', () => {
    for (const supportsObserver of [false, true]) {
        const root = new Set();
        const observed = [];
        const blocks = Array.from({ length: 7 }, () => {
            const classes = new Set();
            return { classes, classList: { add: c => classes.add(c) } };
        });
        const listeners = [];
        let callback;
        const document = {
            documentElement: { scrollHeight: 2000, classList: { add: c => root.add(c) } },
            getElementById: () => ({ style: {} }),
            querySelectorAll: selector => selector === '.fade-in' ? blocks : [],
        };
        const window = { addEventListener: (name, handler) => listeners.push([name, handler]) };
        class Observer {
            constructor(cb) { callback = cb; }
            observe(node) { observed.push(node); }
            unobserve() {}
        }
        runInNewContext(script, { document, window, IntersectionObserver: supportsObserver ? Observer : undefined });
        assert.equal(listeners.filter(([name]) => name === 'scroll').length, 2);
        assert.equal(root.has('reveal-ready'), supportsObserver);
        assert.equal(observed.length, supportsObserver ? 7 : 0);
        if (supportsObserver) {
            callback(blocks.map(target => ({ isIntersecting: true, target })));
            assert.ok(blocks.every(node => node.classes.has('visible')));
        }
    }
});
