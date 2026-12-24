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

    contains(node) { return node === this || this.children.some((child) => child.contains(node)); }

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

function drag(type, target, {dataTransfer, relatedTarget = null} = {}) {
    const event = {
        target, dataTransfer, relatedTarget, defaultPrevented: false,
        preventDefault() { this.defaultPrevented = true; },
    };
    for (let node = target; node; node = node.parentElement) node.events.get(type)?.(event);
    return event;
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
test('sort keyboard selection announces selected word before focus moves and clears pressed state',()=>{
    const {app,window}=fixture();
    const tray=app.querySelector('.tray');
    const cards=tray.querySelectorAll('.card');
    const [a,b]=cards;
    const board=app.querySelector('.board');
    const buckets=app.querySelectorAll('.bucket');
    const firstTarget=buckets[0].querySelector('.group-target');
    const status=app.querySelector('.placement-status');
    assert.equal(cards.length,18);
    assert.ok(cards.every(c=>c.getAttribute('aria-pressed')==='false'));
    a.key('Enter');
    assert.equal(a.classList.contains('selected'),true);
    assert.equal(a.getAttribute('aria-pressed'),'true');
    assert.equal(firstTarget.focused,true);
    assert.equal(status.textContent,'Карточка «'+a.dataset.baseLabel+'» выбрана. Выберите группу.');
    let prevented=false;
    board.events.get('keydown')({key:'Escape',target:firstTarget,preventDefault(){prevented=true;}});
    assert.equal(prevented,true);
    assert.equal(a.getAttribute('aria-pressed'),'false');
    assert.equal(a.classList.contains('selected'),false);
    assert.equal(a.focused,true);
    assert.equal(status.textContent,'Выбор снят.');
    a.key(' '); b.key('Enter');
    assert.equal(a.getAttribute('aria-pressed'),'false');
    assert.equal(b.getAttribute('aria-pressed'),'true');
    const target=buckets[Number(b.dataset.gi)];
    target.click(target.querySelector('.group-target'));
    assert.equal(b.getAttribute('aria-pressed'),'false');
    assert.match(status.textContent,/помещена в группу/);
    b.key('Enter');
    assert.equal(b.getAttribute('aria-pressed'),'true');
    b.key('Enter');
    assert.equal(b.getAttribute('aria-pressed'),'false');
    assert.equal(status.textContent,'Выбор снят.');
    a.key('Enter');
    app.querySelectorAll('.ghost').find(el=>el.textContent==='Заново').click();
    assert.equal(a.getAttribute('aria-pressed'),'false');
    assert.equal(status.textContent,'');
    assert.equal(tray.querySelectorAll('.card').length,18);
    assert.ok(tray.querySelectorAll('.card').every(c=>c.getAttribute('aria-pressed')==='false'));
    assert.equal(window.SGX_ROUND_RESULT,undefined);
});
test('sort drag/check behavior remains unchanged and selected state clears on drop',()=>{
    const {app,window}=fixture();
    const tray=app.querySelector('.tray');
    const buckets=app.querySelectorAll('.bucket');
    const [a,b]=tray.querySelectorAll('.card');
    const dataTransfer={setData(){},effectAllowed:''};
    const status=app.querySelector('.placement-status');
    const zone=buckets[Number(b.dataset.gi)].querySelector('.drop');
    a.key('Enter');
    b.events.get('dragstart')({dataTransfer});
    assert.equal(b.classList.contains('dragging'),true);
    zone.events.get('drop')({preventDefault(){}});
    b.events.get('dragend')();
    assert.equal(a.getAttribute('aria-pressed'),'false');
    assert.equal(b.getAttribute('aria-pressed'),'false');
    assert.equal(b.parentElement,zone);
    assert.match(status.textContent,/помещена в группу/);
    app.querySelector('.primary').click();
    assert.equal(status.textContent,'Верно 1 / 18.');
    a.events.get('dragstart')({dataTransfer});
    a.events.get('dragend')();
    assert.equal(a.classList.contains('dragging'),false);
    buckets[0].click(buckets[0].querySelector('.group-target'));
    assert.equal(a.parentElement,tray.querySelector('.drop'));
    assert.equal(a.getAttribute('aria-pressed'),'false');
    assert.equal(status.textContent,'Верно 1 / 18.');
    assert.equal(window.SGX_ROUND_RESULT,undefined);
});

test('sort accepts dropping a card on its visible group heading',()=>{
    const {app}=fixture();
    const card=app.querySelector('.tray').querySelector('.card');
    const bucket=app.querySelectorAll('.bucket')[Number(card.dataset.gi)];
    const heading=bucket.querySelector('.group-target');
    const zone=bucket.querySelector('.drop');
    const dataTransfer={setData(){},effectAllowed:''};
    let placements=0;
    const append=zone.appendChild.bind(zone);
    zone.appendChild=(child)=>{ placements++; return append(child); };
    drag('dragstart',card,{dataTransfer});
    assert.equal(drag('dragover',heading,{dataTransfer}).defaultPrevented,true);
    assert.equal(bucket.classList.contains('over'),true);
    drag('dragleave',heading,{relatedTarget:zone});
    assert.equal(bucket.classList.contains('over'),true);
    drag('dragleave',zone,{relatedTarget:app.querySelector('.tray')});
    assert.equal(bucket.classList.contains('over'),false);
    drag('dragover',heading,{dataTransfer});
    assert.equal(drag('drop',heading).defaultPrevented,true);
    drag('dragend',card);
    assert.equal(card.parentElement,zone);
    assert.equal(placements,1);
    drag('dragstart',card,{dataTransfer});
    drag('dragover',zone,{dataTransfer});
    assert.equal(drag('drop',zone).defaultPrevented,true);
    drag('dragend',card);
    assert.equal(card.parentElement,zone);
    assert.equal(placements,2);
    assert.equal(bucket.classList.contains('over'),false);
    assert.equal(app.querySelector('.score').textContent,'Размещено 1 / 18');
});
