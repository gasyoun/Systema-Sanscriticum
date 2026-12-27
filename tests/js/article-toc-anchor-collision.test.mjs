import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const template = readFileSync(new URL('../../resources/views/articles/show.blade.php', import.meta.url), 'utf8');
const block = template.match(/const items = \[\];\n    headings\.forEach\(function\(h, idx\) \{[\s\S]*?\n    \}\);/);
assert.ok(block, 'article TOC heading loop found');
const buildToc = new Function('headings', 'document', 'tocList', block[0] + '\nreturn items;');

function render({ before = [], headings, after = [] }) {
    const nodes = [...before, ...headings, ...after];
    const tocList = { children: [], appendChild(child) { this.children.push(child); } };
    const document = {
        getElementById(id) { return nodes.find(node => node.id === id) || null; },
        createTextNode(text) { return { nodeType: 3, textContent: text }; },
        createElement(tag) {
            return { tag, children: [], appendChild(child) { this.children.push(child); } };
        },
    };

    const items = buildToc(headings, document, tocList);

    return { nodes, headings, items, document, tocList };
}

test('article TOC preserves existing authored IDs and stable default IDs', () => {
    const headings = [{ id: '', textContent: 'First' }, { id: 'authored', textContent: 'Second' }, { id: '', textContent: 'Third' }];
    const result = render({ headings });
    assert.deepEqual(headings.map(h => h.id), ['s1', 'authored', 's3']);
    assert.deepEqual(result.items.map(item => item.link.href), ['#s1', '#authored', '#s3']);
    for (const item of result.items) {
        assert.equal(result.document.getElementById(item.link.href.slice(1)), item.el);
    }
});

test('article TOC generated IDs avoid earlier and later authored fragment collisions', () => {
    const before = [{ id: 's1', textContent: 'Existing aside' }];
    const headings = [{ id: '', textContent: 'First' }, { id: 's1-2', textContent: 'Authored heading' }, { id: '', textContent: 'Third' }];
    const after = [{ id: 's3', textContent: 'Existing later section' }];
    const result = render({ before, headings, after });

    assert.deepEqual(headings.map(h => h.id), ['s1-3', 's1-2', 's3-2']);
    assert.deepEqual(result.items.map(item => item.link.href), ['#s1-3', '#s1-2', '#s3-2']);
    assert.equal(new Set(result.nodes.map(node => node.id)).size, result.nodes.length);
    assert.deepEqual([before[0].id, after[0].id], ['s1', 's3']);
    assert.equal(result.tocList.children.length, 3);
    for (const item of result.items) {
        assert.equal(result.document.getElementById(item.link.href.slice(1)), item.el);
    }
});

test('article TOC stays hidden until its links are built', () => {
    assert.match(template, /<aside\b[^>]*\bid="articleSidebar"[^>]*\bhidden\b[^>]*>/);
    const source = template.match(/const headings = body\.querySelectorAll\('h2'\);[\s\S]*?\n    tocAside\.hidden = false;/);
    assert.ok(source, 'TOC reveal follows the heading guard and build');
    const run = new Function('body', 'document', 'tocList', 'tocAside', source[0]);
    for (const count of [0, 1, 2]) {
        const headings = Array.from({ length: count }, (_, i) => ({ id: '', textContent: 'Heading ' + (i + 1) }));
        const sidebar = { hidden: true };
        const tocList = { children: [], appendChild(child) { this.children.push(child); } };
        const document = {
            getElementById(id) { return headings.find(h => h.id === id) || null; },
            createTextNode(text) { return { nodeType: 3, textContent: text }; },
            createElement(tag) { return { tag, children: [], appendChild(child) { this.children.push(child); } }; },
        };
        run({ querySelectorAll: () => headings }, document, tocList, sidebar);
        assert.equal(sidebar.hidden, count < 2);
        assert.equal(tocList.children.length, count < 2 ? 0 : count);
    }
});

test('article TOC keeps ordinary heading typography as plain text', () => {
    const headings = [{ id: 'comparison', textContent: '  A < B & C  ' }, { id: 'grammar', textContent: 'Grammatik' }];
    const { items } = render({ headings });
    assert.equal(items[0].link.href, '#comparison');
    const [number, label] = items[0].link.children;
    assert.equal(items[0].link.children.length, 2);
    assert.equal(number.tag, 'span');
    assert.equal(number.className, 'toc-num');
    assert.equal(number.textContent, '1');
    assert.equal(label.nodeType, 3);
    assert.equal(label.textContent, 'A < B & C');
});
