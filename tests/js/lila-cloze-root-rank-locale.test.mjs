import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { createContext, runInContext } from 'node:vm';

const asset = path => readFileSync(new URL('../../public/lila/' + path, import.meta.url), 'utf8');
const engine = asset('cloze/engine.js');
const rank = asset('cloze/root-rank/index.html');
const verbFill = asset('cloze/verb-fill/index.html');
const locale = asset('locale.js');
const roots = asset('roots/data.js');

class Element {
    constructor(tag) {
        this.tagName = tag;
        this.className = '';
        this.children = [];
        this.attributes = new Map();
        this.events = new Map();
        this.textContent = '';
        this.value = '';
        this.lang = '';
        this.classList = {
            contains: name => this.className.split(' ').includes(name),
            add: name => { if (!this.classList.contains(name)) this.className += ' ' + name; },
            remove: (...names) => { this.className = this.className.split(' ').filter(name => !names.includes(name)).join(' '); },
            toggle: (name, value = !this.classList.contains(name)) => {
                if (value) this.classList.add(name); else this.classList.remove(name);
                return value;
            },
        };
    }

    set innerHTML(text) { this.children = []; this.textContent = text; }
    appendChild(child) { this.children.push(child); return child; }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    getAttribute(name) { return this.attributes.get(name) ?? null; }
    removeAttribute(name) { this.attributes.delete(name); }
    addEventListener(type, handler) { this.events.set(type, handler); }
    click() { this.events.get('click')?.(); }
}

function fixture(page, preference) {
    const bootstrap = page.match(/<script>([\s\S]*?)<\/script>/i);
    assert.ok(bootstrap);
    const elements = Object.fromEntries(
        Object.entries({ app: 'div', 'pg-h1': 'h1', 'pg-footer': 'footer', 'locale-toggle': 'div' })
            .map(([id, tag]) => [id, new Element(tag)]),
    );
    const context = createContext({
        document: {
            createElement: tag => new Element(tag),
            createTextNode: text => Object.assign(new Element('#text'), { textContent: text }),
            getElementById: id => elements[id],
        },
        localStorage: { getItem: () => preference },
        setInterval: () => 1,
    });
    context.window = context;
    if (page === rank) {
        if (preference !== undefined) runInContext(locale, context);
        runInContext(roots, context);
    }
    runInContext(engine, context);
    runInContext(bootstrap[1], context);
    const all = node => [node, ...node.children.flatMap(all)];
    const nodes = () => all(elements.app);
    const byClass = name => nodes().find(node => node.classList.contains(name));
    const selects = () => nodes().filter(node => node.tagName === 'select');
    return { elements, byClass, selects };
}

test('English rank instructions match live controls, names and check feedback', () => {
    const { elements, byClass, selects } = fixture(rank, 'en');
    const check = byClass('primary');
    const reset = byClass('ghost');
    const first = selects()[0];
    assert.match(byClass('task').textContent, /press “Check”/);
    assert.equal(check.textContent, 'Check');
    assert.equal(reset.textContent, 'Start over');
    assert.equal(elements['pg-h1'].lang, 'en');
    assert.equal(elements['pg-footer'].lang, 'en');
    assert.equal(byClass('task').lang, 'en');
    assert.equal(byClass('toolbar').lang, 'en');
    assert.equal(byClass('timer').getAttribute('aria-label'), 'Round timer');
    assert.equal(first.getAttribute('aria-label'), 'Blank 1');
    assert.equal(first.lang, 'en');
    assert.equal(selects().length, 25);
    for (const select of selects()) {
        assert.deepEqual(select.children.map(option => option.value), ['', '1–5', '6–10', '11–15', '16–20', '21–25']);
    }
    assert.equal(byClass('score').textContent, 'Filled: 0 / 25');
    first.value = '6–10';
    first.events.get('change')();
    check.click();
    assert.equal(byClass('check-status').textContent, 'Correct: 0 of 25.');
    const incorrect = elements.app.children.find(node => node.id === first.getAttribute('aria-describedby'));
    assert.equal(incorrect.textContent, 'Incorrect answer.');
    assert.equal(incorrect.lang, 'en');
    first.value = '1–5';
    first.events.get('change')();
    check.click();
    assert.equal(byClass('check-status').textContent, 'Correct: 1 of 25.');
    const correct = elements.app.children.find(node => node.id === first.getAttribute('aria-describedby'));
    assert.equal(correct.textContent, 'Correct answer.');
    assert.equal(correct.lang, 'en');
    reset.click();
    assert.equal(selects()[0].value, '');
    assert.equal(byClass('check-status').textContent, '');
    assert.equal(byClass('score').textContent, 'Filled: 0 / 25');
});

test('Russian rank controls and the no-locale fallback stay unchanged', () => {
    for (const preference of ['ru', undefined]) {
        const { elements, byClass, selects } = fixture(rank, preference);
        assert.equal(elements['pg-h1'].textContent, 'Угадайте ранг корня');
        assert.equal(byClass('primary').textContent, 'Проверить');
        assert.equal(byClass('ghost').textContent, 'Заново');
        assert.equal(byClass('score').textContent, 'Заполнено 0 / 25');
        assert.equal(byClass('timer').getAttribute('aria-label'), 'Время раунда');
        assert.equal(selects()[0].getAttribute('aria-label'), 'Пропуск 1');
        byClass('primary').click();
        assert.equal(byClass('check-status').textContent, 'Верно 0 из 25.');
    }
});

test('the three other packs keep the default Russian UI and labels', () => {
    for (const [page, count] of [
        [verbFill, 11],
        [asset('cloze/interrogative-accusative/index.html'), 16],
        [asset('cloze/demonstrative-pronouns/index.html'), 12],
    ]) {
        const { byClass, selects } = fixture(page, 'en');
        assert.equal(selects().length, count);
        assert.equal(byClass('primary').textContent, 'Проверить');
        assert.equal(byClass('score').textContent, 'Заполнено 0 / ' + count);
        assert.equal(selects()[0].getAttribute('aria-label'), 'Пропуск 1');
    }
    const { byClass, selects } = fixture(verbFill, 'en');
    const hint = byClass('ghost');
    assert.equal(hint.textContent, 'Показать подсказки');
    hint.click();
    assert.equal(hint.textContent, 'Скрыть подсказки');
    assert.equal(selects()[0].getAttribute('aria-label'), 'Пропуск 1 — идет');
});
