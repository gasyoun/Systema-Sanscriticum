import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const engine = readFileSync(new URL('../../public/lila/table/engine.js', import.meta.url), 'utf8');
const page = readFileSync(new URL('../../public/lila/table/masc-i-nominative/index.html', import.meta.url), 'utf8');
const inline = [...page.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];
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
            toggle: (name, force = !this.flags.has(name)) => { if(force)this.flags.add(name);else this.flags.delete(name);return force; },
        };
        this.textContent = '';
    }
    set className(value) { this.flags = new Set(value.split(/\s+/).filter(Boolean)); }
    get className() { return [...this.flags].join(' '); }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    getAttribute(name) { return this.attributes.get(name) ?? null; }
    addEventListener(type, handler) { this.events.set(type, handler); }
    appendChild(child) { if(child.parent) child.parent.children.splice(child.parent.children.indexOf(child),1); this.children.push(child); child.parent=this; }
    querySelector(selector) { return this.children.find(child=>child.classList.contains(selector.slice(1)))??null; }
    click() { let stopped=false; this.events.get('click')?.({target:this,stopPropagation(){stopped=true;}}); if(!stopped) this.parent?.click(); }
    key(key) { this.events.get('keydown')?.({target:this,key,preventDefault(){}}); }
    set innerHTML(value) { this.html = value; this.children.forEach(child=>{child.parent=null;}); this.children = []; }
    get innerHTML() { return this.html ?? ''; }
}

function fixture(){
    const root=new Element('div');
    const window={};
    const document={createElement:tag=>new Element(tag),getElementById:()=>root};
    const sandbox={document,window,setInterval:()=>1};
    runInNewContext(engine,sandbox);
    sandbox.TableExercise=window.TableExercise;
    runInNewContext(inline,sandbox);
    const table=root.children.find(c=>c.classList.contains('board-wrap')).children[0];
    const pool=root.children.find(c=>c.classList.contains('pool'));
    const toolbar=root.children.find(c=>c.classList.contains('toolbar'));
    return {table,pool,toolbar,window};
}
test('table keyboard exposes selection, filled-cell values and checked feedback; reset clears state',()=>{
    const {table,pool,toolbar,window}=fixture();
    const first=table.children[1].children[1],second=table.children[1].children[2];
    const a=pool.children.find(c=>c.getAttribute('data-value')==='कपिः');
    const b=pool.children.find(c=>c.getAttribute('data-value')==='सारथिः');
    const right=pool.children.find(c=>c.getAttribute('data-value')==='नृपतिः');
    const check=toolbar.children.find(c=>c.classList.contains('primary'));
    const score=toolbar.children.find(c=>c.classList.contains('score'));
    const reset=toolbar.children.find(c=>c.classList.contains('ghost'));
    assert.equal(pool.children.length,9);
    assert.equal(first.getAttribute('aria-label'),'Ячейка 2,2');
    assert.equal(a.getAttribute('aria-pressed'),'false');
    a.key('Enter');
    assert.equal(a.getAttribute('aria-pressed'),'true');
    first.key('Enter');
    assert.equal(a.getAttribute('aria-pressed'),'false');
    assert.equal(first.getAttribute('aria-label'),'Ячейка 2,2 — कपिः');
    b.key('Enter'); second.key('Enter');
    assert.equal(second.getAttribute('aria-label'),'Ячейка 2,3 — सारथिः');
    check.click();
    assert.equal(first.classList.contains('correct'),true);
    assert.equal(second.classList.contains('wrong'),true);
    assert.equal(first.getAttribute('aria-label'),'Ячейка 2,2 — कपिः — Ответ верный');
    assert.equal(second.getAttribute('aria-label'),'Ячейка 2,3 — सारथिः — Ответ неверный');
    assert.equal(score.getAttribute('role'),'status');
    assert.equal(score.textContent,'Верно 1 / 9');
    right.key(' ');
    assert.equal(right.getAttribute('aria-pressed'),'true');
    assert.equal(score.textContent,'Заполнено 2 / 9');
    assert.equal(first.getAttribute('aria-label'),'Ячейка 2,2 — कपिः');
    second.key('Enter');
    assert.equal(second.getAttribute('aria-label'),'Ячейка 2,3 — नृपतिः');
    assert.ok(pool.children.includes(b));
    check.click();
    assert.equal(second.getAttribute('aria-label'),'Ячейка 2,3 — नृपतिः — Ответ верный');
    assert.equal(score.textContent,'Верно 2 / 9');
    right.key('Enter');
    const third=table.children[1].children[3];
    third.key('Enter');
    assert.equal(second.getAttribute('aria-label'),'Ячейка 2,3');
    assert.equal(third.getAttribute('aria-label'),'Ячейка 2,4 — नृपतिः');
    reset.click();
    assert.equal(pool.children.length,9);
    assert.equal(table.children[1].children[1].getAttribute('aria-label'),'Ячейка 2,2');
    assert.ok(pool.children.every(c=>c.getAttribute('aria-pressed')==='false'));
    assert.equal(score.textContent,'Заполнено 0 / 9');
    assert.equal(window.SGX_ROUND_RESULT,undefined);
});
