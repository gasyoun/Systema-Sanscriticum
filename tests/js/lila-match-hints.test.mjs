import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const engine = readFileSync(new URL('../../public/lila/match/engine.js', import.meta.url), 'utf8');
const page = readFileSync(new URL('../../public/lila/match/verb-roots/index.html', import.meta.url), 'utf8');
const inline = [...page.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];
let config;
const mount = (_app, cfg) => { config = cfg; };
const MatchExercise = { mount };
new Function('window', 'document', 'MatchExercise', inline)(
    { MatchExercise }, { getElementById: () => ({}) }, MatchExercise,
);
assert.equal(config.pairs.length, 11);

const section = (start, end) => {
    const from = engine.indexOf(start);
    const to = engine.indexOf(end, from);
    assert.ok(from >= 0 && to > from);
    return engine.slice(from, to);
};
const source = [
    section('    function updateCardName', '    function clearMark'),
    section('    function makeCard', '    function linkedCount'),
    section('    hintBtn.addEventListener("click"', '    checkBtn.addEventListener("click"'),
].join('\n');

function fixture() {
    const classes = new Set();
    const container = {
        classList: {
            contains: (name) => classes.has(name),
            toggle(name) {
                if (classes.delete(name)) return false;
                classes.add(name);
                return true;
            },
        },
    };
    const cards = [];
    const board = { querySelectorAll: () => cards };
    const hintBtn = {
        textContent: '',
        attributes: {},
        setAttribute(name, value) { this.attributes[name] = value; },
        addEventListener(_type, fn) { this.click = fn; },
    };
    function el() {
        const attrs = {};
        const flags = new Set();
        return {
            attrs,
            dataset: {},
            classList: {
                contains: (name) => flags.has(name),
                add: (name) => flags.add(name),
                remove: (name) => flags.delete(name),
            },
            setAttribute: (name, value) => { attrs[name] = value; },
            addEventListener() {},
        };
    }
    const api = new Function('container', 'board', 'hintBtn', 'el', 'esc',
        source + '; return {makeCard, updateCardName};')(
        container, board, hintBtn, el, String,
    );
    function build() {
        cards.length = 0;
        config.pairs.forEach((pair, i) => {
            cards.push(api.makeCard(pair.left, i, 'l'), api.makeCard(pair.right, i, 'r'));
        });
    }
    build();
    return { cards, hintBtn, api, build };
}

test('match hidden hints are absent from accessible names until toggled on', () => {
    const { cards, hintBtn, api, build } = fixture();
    assert.equal(cards.length, 22);
    const assertNames = (includeHints) => {
        config.pairs.forEach((pair, i) => {
            for (const [offset, item] of [[0, pair.left], [1, pair.right]]) {
                const expected = item.text + (includeHints && item.hint ? ' — ' + item.hint : '');
                assert.equal(cards[2 * i + offset].attrs['aria-label'], expected);
            }
        });
    };
    assertNames(false);
    hintBtn.click();
    assert.equal(hintBtn.attributes['aria-pressed'], 'true');
    assertNames(true);
    build(); // A reset keeps the visual hint state; accessible labels must follow it.
    assertNames(true);
    hintBtn.click();
    assert.equal(hintBtn.attributes['aria-pressed'], 'false');
    assertNames(false);
    const card = cards[1];
    card.dataset.hueSlot = '0';
    card.classList.add('correct');
    api.updateCardName(card);
    assert.equal(card.attrs['aria-label'], 'sphur- — связь 1 — верно');
    hintBtn.click();
    assert.equal(card.attrs['aria-label'], 'sphur- — дрожать, трепетать — связь 1 — верно');
    hintBtn.click();
    assert.equal(card.attrs['aria-label'], 'sphur- — связь 1 — верно');
});
