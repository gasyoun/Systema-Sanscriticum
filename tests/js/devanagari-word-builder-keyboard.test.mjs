import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const app = readFileSync(new URL('../../public/interactive/devanagari-de7107/app.js', import.meta.url), 'utf8');
const dataSource = readFileSync(new URL('../../public/interactive/devanagari-de7107/data.js', import.meta.url), 'utf8');
const { MODULES, BUILD_WORDS } = new Function(dataSource + '; return {MODULES, BUILD_WORDS};')();
const begin = app.indexOf('function exBuild(');
const end = app.indexOf('/* --- порядок варнамалы', begin);
assert.ok(begin >= 0 && end > begin);
const source = app.slice(begin, end);

class Element {
    constructor(tag, cls, html) {
        this.tagName = tag;
        this.className = cls || '';
        this.html = html || '';
        this.children = [];
        this.dataset = {};
        this.textContent = html || '';
        this.classes = new Set(this.className.split(' '));
        this.classList = {
            contains: (name) => this.classes.has(name),
            add: (name) => this.classes.add(name),
            remove: (name) => this.classes.delete(name),
        };
    }

    appendChild(child) {
        this.children.push(child);
        child.parent = this;
    }

    insertBefore(child, reference) {
        this.children.splice(this.children.indexOf(reference), 0, child);
        child.parent = this;
    }

    focus() { focused = this; }
    activate() { assert.equal(this.tagName, 'button'); assert.notEqual(this.disabled, true); this.onclick({detail:0}); }

    remove() {
        this.parent.children.splice(this.parent.children.indexOf(this), 1);
    }

    set innerHTML(value) { this.html = value; this.children = []; }
    get innerHTML() { return this.html; }
}


let focused;
const css=readFileSync(new URL('../../public/interactive/devanagari-de7107/course.css', import.meta.url),'utf8');

function fixture(block) {
    const zone=new Element('div');
    const scores=[];
    const run=new Function('BUILD_WORDS','shuffle','el','esc','speakAvailable','saveScore',source+'; return exBuild;')(
        BUILD_WORDS,items=>items.slice(),(...args)=>new Element(...args),String,()=>false,(_id,pct)=>scores.push(pct),
    );
    run(zone,block,'fixture');
    const find=cls=>zone.children.find(c=>c.className===cls);
    function fill(parts) {
        for(const part of parts){
            const tile=find('build-pool').children.find(c=>c.dataset.p===part&&!c.disabled);
            assert.ok(tile);
            assert.equal(tile.type,'button');
            tile.activate();
            assert.ok(find('build-pool').children.filter(c=>c.classList.contains('used')).every(c=>c.disabled));
        }
    }
    const slots=()=>find('build-slots').children;
    const pool=()=>find('build-pool').children;
    const actions=()=>zone.children.find(c=>c.className==='btnrow');
    return {zone,scores,fill,slots,pool,actions};
}

for(const moduleId of [5,7]){
    const block=MODULES.find(m=>m.id===moduleId).blocks.find(b=>b.kind==='build');
    test('module '+moduleId+' native keyboard correction and focus survive pool rebuild',()=>{
        const f=fixture(block);
        const first=BUILD_WORDS[block.words[0]].parts;
        assert.ok(first.length>1);
        assert.ok(f.slots().every(s=>s.tagName==='button'&&s.type==='button'&&s.disabled));
        f.fill(first.slice().reverse());
        assert.ok(f.actions(),'wrong result must be shown');
        assert.ok(f.slots().every(s=>!s.disabled));
        assert.equal(focused,f.slots()[0],'focus first removable slot after wrong check');
        for(const slot of f.slots()){
            slot.activate();
            assert.equal(slot.disabled,true);
            assert.ok(f.pool().includes(focused),'focus an available tile after removing a slot');
            assert.equal(focused.disabled,false);
        }
        assert.equal(f.actions(),undefined);
        f.fill(first);
        assert.ok(f.slots().every(s=>s.disabled));
        assert.ok(f.pool().every(t=>t.disabled));
        assert.equal(focused,f.actions().children.at(-1),'focus Next after correct check');
        focused.activate();
        assert.equal(focused,f.pool()[0],'focus new word first tile after Next');
        for(const key of block.words.slice(1)){
            f.fill(BUILD_WORDS[key].parts);
            assert.equal(focused,f.actions().children.at(-1));
            focused.activate();
        }
        assert.match(f.zone.innerHTML,new RegExp(block.words.length+' / '+block.words.length));
        assert.deepEqual(f.scores,[100]);
        assert.equal(focused.innerHTML,'Сначала');
        focused.activate();
        assert.equal(focused,f.pool()[0]);
        assert.ok(f.slots().every(s=>s.disabled));
        assert.match(css,/\.slot:focus-visible,\s*\.tile:focus-visible\s*\{[^}]*outline:/);
    });
}
