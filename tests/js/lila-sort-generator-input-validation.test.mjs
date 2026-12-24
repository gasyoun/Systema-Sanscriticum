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
    const copied = [];
    const sandbox = {
        navigator: { clipboard: { writeText(text) { copied.push(text); return Promise.resolve(); } } },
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
    return { ids, intervals, window, copied };
}

test('generator reports nonblank line without card text instead of silently omitting authored item', async()=>{
    const {ids,intervals,copied}=fixture();
    ids['load-example'].click();
    assert.equal(ids.preview.querySelectorAll('.card').length,9);
    const previous=ids.preview.children[0];
    const fields=ids.groups.querySelectorAll('.g-items');
    const original=fields[1].value;
    fields[1].value=original+'\n\n  | orphan hint';
    ids.build.click();
    assert.match(ids.status.textContent,/Группа 2.*строке 5/);
    assert.equal(ids.download.disabled,true);
    assert.equal(ids['copy-json'].disabled,true);
    assert.equal(ids.preview.children[0],previous,'keep previous valid preview visible');
    assert.equal(intervals.size,1);
    fields[1].value=original+'\n\n  देवी | goddess | feminine';
    ids['add-group'].click(); // entirely blank unused group is ignored
    ids.build.click();
    assert.equal(ids.download.disabled,false);
    assert.equal(ids['copy-json'].disabled,false);
    assert.equal(ids.preview.querySelectorAll('.card').length,10);
    assert.match(ids.status.textContent,/3 групп, 10 элементов/);
    assert.equal(intervals.size,1);
    ids['copy-json'].click();
    await Promise.resolve();
    assert.equal(copied.length,1);
    const config=JSON.parse(copied[0]);
    assert.equal(config.groups.length,3);
    assert.equal(Object.hasOwn(config,'validationError'),false);
    assert.deepEqual(config.groups[1].items.at(-1),{text:'देवी',hint:'goddess | feminine'});
});

test('generator disables outdated exports until the author rebuilds the edited exercise', () => {
    const { ids } = fixture();
    const available = (expected) => {
        assert.equal(!ids.download.disabled, expected);
        assert.equal(!ids['copy-json'].disabled, expected);
        if (!expected) assert.match(ids.status.textContent, /Настройки изменились.*Собрать и показать/);
    };

    ids['load-example'].click();
    available(true);
    const previous = ids.preview.children[0];

    ids['f-task'].value = 'Новое задание';
    ids['f-task'].oninput?.();
    available(false);
    assert.equal(ids.preview.children[0], previous);
    ids.build.click();
    available(true);
    assert.equal(ids.preview.querySelector('.task').textContent, 'Новое задание');

    const items = ids.groups.querySelector('.g-items');
    items.value += '\nदेवः';
    ids.groups.oninput?.({ target: items });
    available(false);
    ids.build.click();
    available(true);
    assert.equal(ids.preview.querySelectorAll('.card').length, 10);

    ids.groups.querySelectorAll('.group-card').at(-1).querySelector('.remove').click();
    available(false);
    ids.build.click();
    available(true);
    assert.equal(ids.preview.querySelectorAll('.card').length, 7);

    ids['add-group'].click();
    available(false);
    ids.build.click();
    available(true);
    assert.equal(ids.preview.querySelectorAll('.card').length, 7);
});

test('generator rejects a named empty group while preserving unused blank placeholders', async () => {
    const { ids, intervals, copied } = fixture();
    ids['load-example'].click();
    const previous = ids.preview.children[0];
    ids['add-group'].click();
    const label = ids.groups.querySelectorAll('.g-label').at(-1);
    const items = ids.groups.querySelectorAll('.g-items').at(-1);
    label.value = 'Синтетическая пустая группа';
    ids.build.click();
    assert.match(ids.status.textContent, /Синтетическая пустая группа.*хотя бы один элемент/);
    assert.equal(ids.download.disabled, true);
    assert.equal(ids['copy-json'].disabled, true);
    assert.equal(ids.preview.children[0], previous);
    assert.equal(intervals.size, 1);
    label.value = '';
    ids.build.click();
    assert.match(ids.status.textContent, /3 групп, 9 элементов/);
    assert.equal(ids.preview.querySelectorAll('.bucket').length, 3);
    assert.equal(ids.download.disabled, false);
    label.value = 'Синтетическая группа';
    items.value = 'fixture';
    ids.build.click();
    assert.match(ids.status.textContent, /4 групп, 10 элементов/);
    assert.equal(ids.preview.querySelectorAll('.bucket').length, 4);
    assert.equal(ids.preview.querySelectorAll('.card').length, 10);
    assert.equal(ids.download.disabled, false);
    ids['copy-json'].click();
    await Promise.resolve();
    assert.equal(JSON.parse(copied.at(-1)).groups.length, 4);
    assert.equal(intervals.size, 1);
});
