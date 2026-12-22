import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const read = path => readFileSync(new URL('../../public/interactive/devanagari-de7107/' + path, import.meta.url), 'utf8');
const app = read('app.js');
const data = read('data.js');
const css = read('course.css');
const helpers = app.slice(app.indexOf('function $(sel'), app.indexOf('/* случайный слог'));
const flashcards = app.slice(app.indexOf('function exFlash('), app.indexOf('/* --- тренажёр слогов --- */'));
class Element {
    constructor(tag='div') {
        this.tag=tag; this.children=[]; this.classes=new Set();
        this.classList={add:name=>this.classes.add(name)};
    }
    set innerHTML(html) {
        this.html=html; this.children=[];
        if(this.className==='flashcard'){
            this.faces=[...html.matchAll(/<(?:div|span) class="face( back)?"([^>]*)>/g)].map(m=>{
                const attrs=new Map();
                if(/aria-hidden="true"/.test(m[2]))attrs.set('aria-hidden','true');
                return {back:!!m[1],getAttribute:name=>attrs.get(name)??null,setAttribute:(name,value)=>attrs.set(name,value),removeAttribute:name=>attrs.delete(name)};
            });
        }
    }
    get innerHTML(){return this.html??'';}
    appendChild(child){this.children.push(child);return child;}
    querySelector(selector){return this.faces.find(f=>selector==='.face.back'?f.back:!f.back);}
    find(predicate){return predicate(this)?this:this.children.map(node=>node.find(predicate)).find(Boolean);}
    nativeActivation(key){
        assert.equal(this.tag,'button');
        assert.equal(this.type,'button');
        assert.ok(key==='Enter'||key===' ');
        this.onclick();
    }
}
test('native keyboard flashcard hides answer before flip and restores fresh state on next card',()=>{
    const zone=new Element();
    const context={document:{createElement:tag=>new Element(tag)},saveScore(){throw new Error('No synthetic completion expected');}};
    runInNewContext(data,context);
    const block=runInNewContext("MODULES.find(m => m.id === 1).blocks.find(b => b.kind === 'flashcards')",context);
    const exFlash=runInNewContext(helpers+'\n'+flashcards+'\nexFlash',context);
    exFlash(zone,block,'fixture');
    const card=()=>zone.find(node=>node.className==='flashcard');
    const button=label=>zone.find(node=>node.tag==='button'&&node.innerHTML===label);
    function checkUnflipped(){
        const c=card();
        assert.equal(c.tag,'button');
        assert.equal(c.type,'button');
        assert.match(c.innerHTML,/<span class="inner">/);
        assert.equal(c.querySelector('.face').getAttribute('aria-hidden'),null);
        assert.equal(c.querySelector('.face.back').getAttribute('aria-hidden'),'true');
        assert.equal(c.classes.has('flip'),false);
        return c;
    }
    let c=checkUnflipped();
    c.nativeActivation('Enter');
    assert.equal(c.classes.has('flip'),true);
    assert.equal(c.querySelector('.face').getAttribute('aria-hidden'),'true');
    assert.equal(c.querySelector('.face.back').getAttribute('aria-hidden'),null);
    button('Знаю').onclick();
    c=checkUnflipped();
    c.nativeActivation(' ');
    assert.equal(c.querySelector('.face.back').getAttribute('aria-hidden'),null);
    button('Повторить ещё').onclick();
    checkUnflipped();
    assert.match(css,/\.flashcard:focus-visible\s*\{[^}]*outline:/);
});
