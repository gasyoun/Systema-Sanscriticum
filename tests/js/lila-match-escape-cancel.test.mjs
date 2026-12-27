import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const engine = readFileSync(new URL('../../public/lila/match/engine.js', import.meta.url), 'utf8');
const page = readFileSync(new URL('../../public/lila/match/kochergina-l1/index.html', import.meta.url), 'utf8');
const inline = [...page.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];
let active;
class Element {
    constructor(tag) {
        this.tagName = tag;
        this.children = [];
        this.flags = new Set();
        this.attributes = new Map();
        this.events = new Map();
        this.dataset = {};
        this.style = { setProperty() {}, removeProperty() {} };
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
    click(target = this) { this.events.get('click')?.({ target, detail: 0, stopPropagation() {} }); }
    key(key) { this.events.get('keydown')?.({ key, target: this, preventDefault() {} }); }
    focus() { active = this; }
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
        const parts=selector.split(' ');
        function matches(node,token) {
            for(const m of token.matchAll(/\.([\w-]+)/g)) if(!node.classList.contains(m[1]))return false;
            const attr=token.match(/\[data-link-id="([^"]+)"\]/);
            if(attr&&node.dataset.linkId!==attr[1])return false;
            return true;
        }
        const all=this.children.flatMap(child=>[child,...child.querySelectorAll('*')]);
        return all.filter(node=>{
            if(!matches(node,parts.at(-1)))return false;
            let parent=node.parentElement;
            for(let i=parts.length-2;i>=0;i--){
                while(parent&&!matches(parent,parts[i]))parent=parent.parentElement;
                if(!parent)return false;
                parent=parent.parentElement;
            }
            return true;
        });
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


function fixture(cfg){
    active=null;
    const app=new Element('div');
    const window={};
    const document={createElement:tag=>new Element(tag),getElementById:()=>app};
    const sandbox={document,window,setInterval:()=>1};
    runInNewContext(engine,sandbox);
    sandbox.MatchExercise=window.MatchExercise;
    if (cfg) window.MatchExercise.mount(app,cfg);
    else runInNewContext(inline,sandbox);
    const board=app.querySelector('.board');
    return {app,board,window,left:()=>board.querySelectorAll('.side-l .card'),right:()=>board.querySelectorAll('.side-r .card'),
      escape(target,key='Escape'){
        let prevented=false;
        board.events.get('keydown')?.({key,target,preventDefault(){prevented=true;}});
        return prevented;
      }
    };
}
test('keyboard Escape cancels active match across columns and restores original focus',()=>{
    const f=fixture(),left=f.left(),right=f.right();
    assert.equal(left.length,20);
    assert.equal(right.length,20);
    const a=left[0],b=right[0];
    a.focus();a.key('Enter');b.focus();
    assert.equal(a.getAttribute('aria-pressed'),'true');
    assert.equal(active,b);
    assert.equal(f.escape(b,'Tab'),false);
    assert.equal(a.getAttribute('aria-pressed'),'true');
    const outside=new Element('button');outside.focus();
    assert.equal(active,outside);
    // Event outside the board does not dispatch its local handler.
    assert.equal(a.getAttribute('aria-pressed'),'true');
    b.focus();
    assert.equal(f.escape(b),true);
    assert.equal(a.getAttribute('aria-pressed'),'false');
    assert.equal(a.classList.contains('selected'),false);
    assert.equal(active,a);
    assert.equal(f.app.querySelector('.score').textContent,'Соединено 0 / 20');
    assert.equal(f.escape(a),false);
    assert.equal(f.window.SGX_ROUND_RESULT,undefined);
});
test('mouse pair, keyboard unlink, drag/check/reset remain unchanged',()=>{
    const f=fixture();
    const a=f.left()[0],b=f.right().find(c=>c.dataset.pid===a.dataset.pid);
    a.click(); b.click();
    assert.equal(f.app.querySelector('.score').textContent,'Соединено 1 / 20');
    assert.equal(a.getAttribute('aria-pressed'),'false');
    f.app.querySelector('.primary').click();
    assert.equal(f.app.querySelector('.score').textContent,'Верно 1 / 20');
    b.key('Enter');
    assert.equal(f.app.querySelector('.score').textContent,'Соединено 0 / 20');
    const dt={setData(){},effectAllowed:''};
    a.events.get('dragstart')({dataTransfer:dt});
    b.events.get('drop')({preventDefault(){}});
    a.events.get('dragend')();
    assert.equal(f.app.querySelector('.score').textContent,'Соединено 1 / 20');
    f.app.querySelectorAll('.ghost').find(x=>x.textContent==='Заново').click();
    assert.equal(f.app.querySelector('.score').textContent,'Соединено 0 / 20');
    assert.equal(f.left().length,20);
    assert.equal(f.right().length,20);
    assert.ok(f.left().every(c=>c.getAttribute('aria-pressed')==='false'));
    assert.equal(f.window.SGX_ROUND_RESULT,undefined);
});

test('reset ignores a drop from the previous round and keeps new cards unlinked', () => {
    const f = fixture({
        pairs: [
            { left: { text: 'प्र' }, right: { text: 'pra' } },
            { left: { text: 'त्र' }, right: { text: 'tra' } },
        ],
        shuffle: false,
    });
    const dataTransfer = { setData() {}, effectAllowed: '' };
    const old = f.left()[0];
    old.events.get('dragstart')({ dataTransfer });
    f.app.querySelectorAll('.ghost').find(node => node.textContent === 'Заново').click();

    const fresh = f.left()[0];
    const right = f.right()[0];
    right.events.get('drop')({ preventDefault() {} });
    old.events.get('dragend')();
    assert.equal(right.classList.contains('linked'), false);
    assert.equal(right.dataset.linkId, undefined);
    assert.equal(f.app.querySelector('.score').textContent, 'Соединено 0 / 2');

    fresh.events.get('dragstart')({ dataTransfer });
    right.events.get('drop')({ preventDefault() {} });
    fresh.events.get('dragend')();
    assert.equal(right.classList.contains('linked'), true);
    assert.equal(f.app.querySelector('.score').textContent, 'Соединено 1 / 2');
});
