import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const engine = readFileSync(new URL('../../public/lila/table/engine.js', import.meta.url), 'utf8');
const css = readFileSync(new URL('../../public/lila/table/engine.css', import.meta.url), 'utf8');

class Element {
    constructor(tag) {
        this.tagName = tag;
        this.children = [];
        this.attributes = new Map();
        this.events = new Map();
        this.flags = new Set();
        this.classList = {
            contains: (name) => this.flags.has(name),
            add: (...names) => names.forEach((name) => this.flags.add(name)),
            remove: (...names) => names.forEach((name) => this.flags.delete(name)),
        };
        this.textContent = '';
    }
    set className(value) { this.flags = new Set(value.split(/\s+/).filter(Boolean)); }
    get className() { return [...this.flags].join(' '); }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    getAttribute(name) { return this.attributes.get(name) ?? null; }
    addEventListener(type, handler) { this.events.set(type, handler); }
    appendChild(child) { this.children.push(child); }
    set innerHTML(value) { this.html = value; this.children = []; }
    get innerHTML() { return this.html ?? ''; }
}

function fixture(pack) {
    const page = readFileSync(new URL('../../public/lila/table/' + pack + '/index.html', import.meta.url), 'utf8');
    const inline = [...page.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];
    const root = new Element('div');
    const document = { createElement: (tag) => new Element(tag), getElementById: () => root };
    const window = {};
    let intervalCount = 0;
    const sandbox = { document, window, setInterval() { intervalCount++; return 1; } };
    runInNewContext(engine, sandbox);
    const original = window.TableExercise.mount;
    let config;
    const TableExercise = { mount(target, options) { config = options; return original(target, options); } };
    sandbox.TableExercise = TableExercise;
    window.TableExercise = TableExercise;
    runInNewContext(inline, sandbox);
    assert.equal(intervalCount, 1);
    const table = root.children.find((child) => child.classList.contains('board-wrap')).children[0];
    const pool = root.children.find((child) => child.classList.contains('pool'));
    const toolbar = root.children.find((child) => child.classList.contains('toolbar'));
    return { table, pool, toolbar, config, window };
}

for (const [pack, colHeaders, rowHeaders, fillable] of [
    ['masc-i-nominative', 4, 3, 9],
    ['verb-conjugation-grid', 5, 5, 20],
]) {
    test(pack + ': fixed cells are native column/row headers and answer cells stay interactive', () => {
        const { table, pool, toolbar, config, window } = fixture(pack);
        let cols = 0, rows = 0, cells = 0;
        table.children.forEach((tr, r) => tr.children.forEach((cell, c) => {
            if (r < config.fixedRows || c < config.fixedCols) {
                assert.equal(cell.tagName, 'th', 'header [' + r + ',' + c + ']');
                const scope = r < config.fixedRows ? 'col' : 'row';
                assert.equal(cell.getAttribute('scope'), scope);
                if (scope === 'col') cols++;
                else rows++;
                assert.ok(cell.classList.contains('fixed'));
                const text = String(config.cells[r][c]).trim();
                assert.equal(cell.innerHTML, '<span class="fixed-text">' + text + '</span>');
            } else {
                cells++;
                assert.equal(cell.tagName, 'td');
                assert.equal(cell.getAttribute('scope'), null);
                assert.equal(cell.getAttribute('aria-label'), 'Ячейка ' + (r + 1) + ',' + (c + 1));
                assert.equal(cell.tabIndex, 0);
                assert.ok(cell.events.has('keydown'));
                assert.ok(cell.events.has('click'));
                assert.ok(cell.events.has('drop'));
            }
        }));
        assert.equal(cols, colHeaders);
        assert.equal(rows, rowHeaders);
        assert.equal(cells, fillable);
        assert.equal(pool.children.length, fillable);
        assert.equal(toolbar.children.find((child) => child.classList.contains('score')).textContent,
            'Заполнено 0 / ' + fillable);
        assert.equal(window.SGX_ROUND_RESULT, undefined);
    });
}

test('native th inherits the existing table cell and fixed header styling', () => {
    assert.match(css, /\.tablex table\.grid td,\s*\.tablex table\.grid th\s*\{/);
    assert.match(css, /\.tablex table\.grid td\.fixed,\s*\.tablex table\.grid th\.fixed\s*\{/);
    assert.match(css, /\.tablex table\.grid td\.fixed \.fixed-text,\s*\.tablex table\.grid th\.fixed \.fixed-text\s*\{/);
    assert.match(css, /\.tablex table\.grid td\.head-row \.fixed-text,\s*\.tablex table\.grid th\.head-row \.fixed-text\s*\{/);
});
