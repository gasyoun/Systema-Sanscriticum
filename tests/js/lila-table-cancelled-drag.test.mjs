import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const engine = readFileSync(new URL('../../public/lila/table/engine.js', import.meta.url), 'utf8');
const start = engine.indexOf('    function deselectCard()');
const end = engine.indexOf('    function build()', start);
assert.ok(start >= 0 && end > start);
const source = engine.slice(start, end);

class Element {
    constructor(id, text = '') {
        this.id = id;
        this.textContent = text;
        this.attributes = new Map([['data-id', id]]);
        this.events = {};
        this.children = [];
        this.flags = new Set();
        this.classList = {
            contains: (name) => this.flags.has(name),
            add: (...names) => names.forEach((name) => this.flags.add(name)),
            remove: (...names) => names.forEach((name) => this.flags.delete(name)),
        };
    }

    setAttribute(name, value) { this.attributes.set(name, value); }
    getAttribute(name) { return this.attributes.get(name) ?? null; }
    addEventListener(type, handler) { this.events[type] = handler; }

    appendChild(child) {
        if (child.parent) {
            child.parent.children.splice(child.parent.children.indexOf(child), 1);
        }
        this.children.push(child);
        child.parent = this;
    }

    set innerHTML(_) {
        this.children.forEach((child) => { child.parent = null; });
        this.children = [];
    }

    querySelector(selector) {
        if (selector === '.card') return this.children[0] ?? null;
        const id = selector.match(/data-id="([^"]+)"/)?.[1];
        return this.children.find((child) => child.id === id) ?? null;
    }
}

function fixture(config) {
    const pool = new Element('pool');
    const cardA = new Element('c0', config.cells[1][1]);
    const cardB = new Element('c1', config.cells[1][2]);
    pool.appendChild(cardA);
    pool.appendChild(cardB);
    const td = new Element('slot');
    const slot = { td, placed: null, ms: null, answer: config.cells[1][1] };
    const slots = [slot];
    let scoreUpdates = 0;
    const container = { querySelector: (selector) => pool.querySelector(selector) || td.querySelector(selector) };
    const api = new Function('slots', 'pool', 'container', 'clearMarks', 'updateScore',
        'var selectedCard = null, roundStart = 0; function now() { return 100; }\n'
        + source + '\nreturn {wireCard, wireSlot, selected: () => selectedCard};'
    )(slots, pool, container, () => {}, () => { scoreUpdates++; });
    api.wireCard(cardA);
    api.wireCard(cardB);
    api.wireSlot(slot);
    const clickCard = (card) => card.events.click({ stopPropagation() {} });
    const dragStart = (card) => card.events.dragstart({ dataTransfer: { setData() {} } });
    const dragEnd = (card) => card.events.dragend();
    const clickCell = () => td.events.click();
    const drop = (card) => td.events.drop({
        preventDefault() {},
        dataTransfer: { getData: () => card.id },
    });
    return { cardA, cardB, slot, api, clickCard, dragStart, dragEnd, clickCell, drop, scoreUpdates: () => scoreUpdates };
}

for (const pack of ['masc-i-nominative', 'verb-conjugation-grid']) {
    const page = readFileSync(new URL('../../public/lila/table/' + pack + '/index.html', import.meta.url), 'utf8');
    const inline = [...page.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];
    let config;
    const TableExercise = { mount: (_app, cfg) => { config = cfg; } };
    new Function('window', 'document', 'TableExercise', inline)(
        { TableExercise }, { getElementById: () => ({}) }, TableExercise,
    );

    test(pack + ': cancelling a drag leaves no hidden selected card', () => {
        for (const priorSelection of [false, true]) {
            const f = fixture(config);
            if (priorSelection) f.clickCard(f.cardA);
            f.dragStart(f.cardB);
            assert.equal(f.cardA.classList.contains('selected'), false);
            f.dragEnd(f.cardB);
            assert.equal(f.api.selected(), null);
            assert.equal(f.cardB.classList.contains('dragging'), false);
            f.clickCell();
            assert.equal(f.slot.placed, null);
            assert.equal(f.scoreUpdates(), 0);
        }
    });

    test(pack + ': successful drag and ordinary click-to-place still work', () => {
        const f = fixture(config);
        f.clickCard(f.cardA);
        f.dragStart(f.cardB);
        f.drop(f.cardB);
        f.dragEnd(f.cardB);
        assert.equal(f.slot.placed, f.cardB);
        assert.equal(f.api.selected(), null);
        assert.equal(f.cardA.classList.contains('selected'), false);
        assert.equal(f.scoreUpdates(), 1);
        f.clickCard(f.cardA);
        f.clickCell();
        assert.equal(f.slot.placed, f.cardA);
        assert.equal(f.api.selected(), null);
        assert.equal(f.scoreUpdates(), 2);
    });
}
