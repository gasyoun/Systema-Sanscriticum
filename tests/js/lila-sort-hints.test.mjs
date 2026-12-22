import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const engine = readFileSync(new URL('../../public/lila/sort/engine.js', import.meta.url), 'utf8');
const page = readFileSync(new URL('../../public/lila/sort/genders/index.html', import.meta.url), 'utf8');
const inline = [...page.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];
let config;
const SortExercise = { mount: (_app, cfg) => { config = cfg; } };
new Function('window', 'document', 'SortExercise', inline)(
    { SortExercise }, { getElementById: () => ({}) }, SortExercise,
);
assert.equal(config.perRound, 6);
assert.equal(config.groups.length, 3);

const start = engine.includes('    function updateCardName(')
    ? engine.indexOf('    function updateCardName(')
    : engine.indexOf('    function makeCard(');
const end = engine.indexOf('    var dragged = null;', start);
const toggleStart = engine.indexOf('    hintBtn.addEventListener("click"');
const toggleEnd = engine.indexOf('    checkBtn.addEventListener("click"', toggleStart);
assert.ok(start >= 0 && end > start && toggleStart >= 0 && toggleEnd > toggleStart);
const source = engine.slice(start, end) + engine.slice(toggleStart, toggleEnd);

test('sorting card accessible names expose hints only while the visual hint toggle is enabled', () => {
    const classes = new Set();
    const cards = [];
    const container = {
        classList: {
            contains: (name) => classes.has(name),
            toggle(name) {
                if (classes.delete(name)) return false;
                classes.add(name);
                return true;
            },
        },
        querySelectorAll: (selector) => {
            assert.equal(selector, '.card');
            return cards;
        },
    };
    const hintBtn = {
        attributes: {},
        setAttribute(name, value) { this.attributes[name] = value; },
        addEventListener(_type, fn) { this.click = fn; },
    };
    function el() {
        const attrs = {};
        return {
            attrs,
            dataset: {},
            setAttribute: (name, value) => { attrs[name] = value; },
            addEventListener() {},
        };
    }
    const makeCard = new Function('container', 'hintBtn', 'el', 'esc',
        source + '; return makeCard;')(container, hintBtn, el, String);

    const items = config.groups.flatMap((group, gi) =>
        group.items.slice(0, config.perRound).map((item) => ({ item, gi })));
    const build = () => {
        cards.length = 0;
        items.forEach(({ item, gi }, i) => cards.push(makeCard(item, gi, i)));
    };
    const assertNames = (includeHints) => items.forEach(({ item, gi }, i) => {
        const expected = item.text + (includeHints && item.hint ? ' — ' + item.hint : '');
        assert.equal(cards[i].attrs['aria-label'], expected);
        assert.equal(cards[i].dataset.gi, gi);
        assert.equal(cards[i].dataset.qid, i);
    });

    build();
    assert.equal(cards.length, 18);
    assertNames(false);
    hintBtn.click();
    assert.equal(hintBtn.attributes['aria-pressed'], 'true');
    assertNames(true);
    build(); // The visual hint mode persists when the round is rebuilt.
    assertNames(true);
    hintBtn.click();
    assert.equal(hintBtn.attributes['aria-pressed'], 'false');
    assertNames(false);
});
