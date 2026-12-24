import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const engine = readFileSync(new URL('../../public/lila/sort/engine.js', import.meta.url), 'utf8');
const page = readFileSync(new URL('../../public/lila/sort/generator/index.html', import.meta.url), 'utf8');
const generator = [...page.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];

// Minimal synthetic DOM for the actual engine and generator scripts.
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
    click() { this.events.get('click')?.({ target: this, detail: 0 }); }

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
    const ids = Object.fromEntries(
        ['groups', 'status', 'preview', 'download', 'copy-json', 'f-task', 'f-feedback',
            'f-perround', 'add-group', 'build', 'load-example'].map((id) => [id, new Element('div')]),
    );
    const document = {
        createElement: (tag) => new Element(tag),
        getElementById: (id) => ids[id] ?? null,
    };
    const window = {};
    let seq = 0;
    const intervals = new Map();
    const sandbox = {
        document, window,
        setInterval(fn, delay) {
            assert.equal(delay, 500);
            intervals.set(++seq, fn);
            return seq;
        },
        clearInterval(id) { intervals.delete(id); },
    };
    runInNewContext(engine, sandbox);
    sandbox.SortExercise = window.SortExercise;
    runInNewContext(generator, sandbox);
    return { ids, intervals, window };
}

test('rebuilding an authored generator preview keeps one active stopwatch', () => {
    const { ids, intervals, window } = fixture();
    assert.equal(intervals.size, 0);
    ids['load-example'].click();
    assert.equal(intervals.size, 1);
    assert.equal(ids.preview.querySelectorAll('.card').length, 9);
    for (let i = 0; i < 20; i++) ids.build.click();
    assert.equal(intervals.size, 1);
    assert.equal(ids.preview.children.length, 1);
    assert.equal(ids.preview.querySelectorAll('.card').length, 9);
    assert.equal(ids.download.disabled, false);
    assert.equal(ids['copy-json'].disabled, false);
    assert.equal(window.SGX_ROUND_RESULT, undefined);

    // In-round reset does not create another interval.
    ids.preview.querySelectorAll('.ghost').find((button) => button.textContent === 'Заново').click();
    assert.equal(intervals.size, 1);

    // An invalid edit retains the prior preview and its timer.
    const existing = ids.preview.children[0];
    const fields = ids.groups.querySelectorAll('.g-items');
    const before = fields.map((field) => field.value);
    fields.forEach((field) => { field.value = ''; });
    ids.build.click();
    assert.equal(ids.preview.children[0], existing);
    assert.equal(intervals.size, 1);
    assert.equal(ids.download.disabled, true);
    assert.equal(ids['copy-json'].disabled, true);
    fields.forEach((field, i) => { field.value = before[i]; });
    ids.build.click();
    assert.notEqual(ids.preview.children[0], existing);
    assert.equal(intervals.size, 1);
    assert.equal(ids.preview.querySelectorAll('.card').length, 9);
});
