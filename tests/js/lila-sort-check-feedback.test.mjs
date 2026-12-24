import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const engine = readFileSync(new URL('../../public/lila/sort/engine.js', import.meta.url), 'utf8');
const page = readFileSync(new URL('../../public/lila/sort/genders/index.html', import.meta.url), 'utf8');
const inline = [...page.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];
class Element {
    constructor(tag) {
        this.tagName = tag;
        this.children = [];
        this.flags = new Set();
        this.attributes = new Map();
        this.events = new Map();
        this.dataset = {};
        this.style = { setProperty() {} };
        this.value = '';
        this.textContent = '';
        this.classList = {
            contains: (name) => this.flags.has(name),
            add: (...names) => names.forEach((name) => this.flags.add(name)),
            remove: (...names) => names.forEach((name) => this.flags.delete(name)),
            toggle: (name, force = !this.flags.has(name)) => {
                if (force) this.flags.add(name);
                else this.flags.delete(name);
                return force;
            },
        };
    }

    set className(value) { this.flags = new Set(value.trim().split(/\s+/).filter(Boolean)); }
    get className() { return [...this.flags].join(' '); }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    getAttribute(name) { return this.attributes.get(name) ?? null; }
    addEventListener(type, handler) { this.events.set(type, handler); }
    click(target = this) { this.events.get('click')?.({ target, detail: 0 }); }
    key(key) { this.events.get('keydown')?.({ key, target: this, preventDefault() {} }); }
    focus() { this.focused = true; }
    closest(selector) { return this.classList.contains(selector.slice(1)) ? this : this.parentElement?.closest(selector) ?? null; }

    appendChild(child) {
        child.remove();
        this.children.push(child);
        child.parentElement = this;
    }

    remove() {
        if (this.parentElement) {
            const children = this.parentElement.children;
            children.splice(children.indexOf(this), 1);
            this.parentElement = null;
        }
    }

    querySelectorAll(selector) {
        assert.match(selector, /^\.[\w-]+$/);
        const name = selector.slice(1);
        return this.children.flatMap((child) =>
            [...(child.classList.contains(name) ? [child] : []), ...child.querySelectorAll(selector)]);
    }

    querySelector(selector) { return this.querySelectorAll(selector)[0] ?? null; }

    set innerHTML(html) {
        this.children.forEach((child) => { child.parentElement = null; });
        this.children = [];
        this.html = html;
        this.textContent = html;
        if (this.classList.contains('group-card')) {
            for (const [cls, tag, value] of [
                ['remove', 'button', ''],
                ['gname', 'b', ''],
                ['g-label', 'input', html.match(/<input[^>]*class="g-label"[^>]*value="([^"]*)"/)?.[1] ?? ''],
                ['g-sub', 'input', html.match(/<input[^>]*class="g-sub"[^>]*value="([^"]*)"/)?.[1] ?? ''],
                ['g-items', 'textarea', html.match(/<textarea[^>]*class="g-items"[^>]*>([\s\S]*?)<\/textarea>/)?.[1] ?? ''],
            ]) {
                const child = new Element(tag);
                child.className = cls;
                child.value = value;
                this.appendChild(child);
            }
        } else if (this.classList.contains('card')) {
            for (const match of html.matchAll(/<span class="([^"]+)"[^>]*>([\s\S]*?)<\/span>/g)) {
                const child = new Element('span');
                child.className = match[1];
                child.textContent = match[2];
                this.appendChild(child);
            }
        }
    }

    get innerHTML() { return this.html ?? ''; }
}

function fixture() {
    const app = new Element('div');
    const window = {};
    const document = { createElement: tag=>new Element(tag), getElementById:()=>app };
    const sandbox = { document, window, setInterval:()=>1, clearInterval(){} };
    runInNewContext(engine,sandbox);
    sandbox.SortExercise=window.SortExercise;
    runInNewContext(inline,sandbox);
    return { app, window };
}
test('keyboard sort check exposes card correctness and current score, with no hint leakage',()=>{
    const {app,window}=fixture();
    const buckets=app.querySelectorAll('.bucket');
    const tray=app.querySelector('.tray');
    const cards=tray.querySelectorAll('.card');
    assert.equal(cards.length,18);
    const correct=cards[0],wrong=cards[1];
    const cGi=Number(correct.dataset.gi),wGi=Number(wrong.dataset.gi);
    const select=(card,gi)=>{
        card.key('Enter');
        const bucket=buckets[gi];
        bucket.click(bucket.querySelector('.group-target'));
    };
    select(correct,cGi);
    select(wrong,(wGi+1)%buckets.length);
    const check=app.querySelector('.primary');
    const status=app.querySelector('.placement-status');
    assert.equal(status.getAttribute('role'),'status');
    check.click();
    assert.equal(correct.querySelector('.mark').textContent,'✓');
    assert.equal(wrong.querySelector('.mark').textContent,'✕');
    assert.equal(correct.getAttribute('aria-label'),correct.dataset.baseLabel+' — Ответ верный');
    assert.equal(wrong.getAttribute('aria-label'),wrong.dataset.baseLabel+' — Ответ неверный');
    assert.equal(status.textContent,'Верно 1 / 18.');
    const hint=app.querySelectorAll('.ghost').find(el=>el.textContent==='Показать подсказки');
    hint.click();
    assert.equal(wrong.getAttribute('aria-label'),wrong.dataset.baseLabel+' — '+wrong.dataset.hintLabel+' — Ответ неверный');
    hint.click();
    assert.equal(wrong.getAttribute('aria-label'),wrong.dataset.baseLabel+' — Ответ неверный');
    select(wrong,wGi);
    assert.equal(correct.getAttribute('aria-label'),correct.dataset.baseLabel);
    assert.equal(wrong.getAttribute('aria-label'),wrong.dataset.baseLabel);
    assert.equal(correct.querySelector('.mark').textContent,'');
    assert.equal(wrong.querySelector('.mark').textContent,'');
    check.click();
    assert.equal(status.textContent,'Верно 2 / 18.');
    assert.equal(wrong.getAttribute('aria-label'),wrong.dataset.baseLabel+' — Ответ верный');
    app.querySelectorAll('.ghost').find(el=>el.textContent==='Заново').click();
    assert.equal(status.textContent,'');
    assert.equal(app.querySelector('.tray').querySelectorAll('.card').length,18);
    assert.ok(app.querySelectorAll('.card').every(card=>card.getAttribute('aria-label')===card.dataset.baseLabel));
    assert.equal(window.SGX_ROUND_RESULT,undefined);
});
