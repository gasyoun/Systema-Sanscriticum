import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const read = path => readFileSync(new URL('../../public/interactive/devanagari-de7107/' + path, import.meta.url), 'utf8');
const app = read('app.js');
const data = read('data.js');
const helpers = app.slice(app.indexOf('function $(sel'), app.indexOf('/* случайный слог'));
const persistence = app.slice(app.indexOf('var LS_KEY ='), app.indexOf('/* ---------- роутер'));
const flashcards = app.slice(app.indexOf('function exFlash('), app.indexOf('/* --- тренажёр слогов --- */'));

class Element {
    constructor(tag = 'div') {
        this.tag = tag;
        this.children = [];
        this.classList = { add() {} };
    }
    set innerHTML(html) { this.html = html; this.children = []; }
    get innerHTML() { return this.html ?? ''; }
    appendChild(child) { this.children.push(child); return child; }
    find(predicate) {
        return predicate(this) ? this : this.children.map(node => node.find(predicate)).find(Boolean);
    }
}

function complete(repeat) {
    const zone = new Element();
    const saved = new Map();
    const context = {
        document: { createElement: tag => new Element(tag) },
        localStorage: { setItem: (key, value) => saved.set(key, value) },
        SCORM: { available: () => false },
    };
    runInNewContext(data, context);
    const block = runInNewContext("MODULES.find(m => m.id === 1).blocks.find(b => b.kind === 'flashcards')", context);
    const exFlash = runInNewContext(helpers + '\n' + persistence + '\n' + flashcards + '\nexFlash', context);
    const exerciseId = 'm' + block.set + '-' + block.kind;
    exFlash(zone, block, exerciseId);
    const button = label => zone.find(node => node.tag === 'button' && node.innerHTML === label);
    const face = () => zone.find(node => node.className === 'flashcard')
        ?.innerHTML.match(/<span class="dev">([^<]+)<\/span>/)?.[1];
    const shown = [];
    if (repeat) {
        shown.push(face());
        button('Повторить ещё').onclick();
    }
    for (let i = 0; i < 25; i++) {
        shown.push(face());
        button('Знаю').onclick();
    }
    const summary = zone.innerHTML;
    const score = JSON.parse(saved.get('devanagari-course-v1')).scores[exerciseId];
    button('Повторить').onclick();
    const progress = zone.find(node => node.className === 'exscore').innerHTML;
    return { shown, summary, score, progress };
}

test('repeating a flashcard does not add a card to the mastery count or change the saved attempt score', () => {
    const { shown, summary, score, progress } = complete(true);
    assert.equal(shown.length, 26);
    assert.equal(new Set(shown).size, 25);
    assert.equal(shown.at(-1), shown[0]);
    assert.match(summary, /знаете <b>25 \/ 25<\/b>/);
    assert.equal(score, 96);
    assert.match(progress, /Карточка 1 \/ 25 · знаю: 0/);
});

test('finishing without repeats still presents 25 cards and saves 100 percent', () => {
    const { shown, summary, score } = complete(false);
    assert.equal(shown.length, 25);
    assert.equal(new Set(shown).size, 25);
    assert.match(summary, /знаете <b>25 \/ 25<\/b>/);
    assert.equal(score, 100);
});
