import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const app=readFileSync(new URL('../../public/interactive/devanagari-de7107/app.js',import.meta.url),'utf8');
const data=readFileSync(new URL('../../public/interactive/devanagari-de7107/data.js',import.meta.url),'utf8');
const helpers=app.slice(app.indexOf('function $(sel'),app.indexOf('/* ---------- озвучка ---------- */'));
const source=app.slice(app.indexOf('function exDrill('),app.indexOf('/* --- на слух --- */'));
function fixture(moduleId){
    const timers=[],scores=[];
    let active;
    class Element {
        constructor(tag){
            this.tagName=tag;this.children=[];this.attrs=new Map();this.classes=new Set();
            this.classList={add:name=>this.classes.add(name)};
            this.textContent='';this.isConnected=true;
        }
        setAttribute(name,val){this.attrs.set(name,val);}
        getAttribute(name){return this.attrs.get(name)??null;}
        appendChild(child){this.children.push(child);child.parentElement=this;return child;}
        contains(child){return this===child || this.children.some(c=>c.contains(child));}
        set innerHTML(val){
            if(active && this.children.some(c=>c.contains(active)))active=body;
            this.html=val;this.textContent=val.replace(/<[^>]*>/g,'');this.children=[];
        }
        get innerHTML(){return this.html??'';}
        set disabled(value){this._disabled=value;if(value&&active===this)active=body;}
        get disabled(){return this._disabled;}
        find(fn){return fn(this)?this:this.children.map(c=>c.find(fn)).find(Boolean);}
        querySelector(selector){return this.children.map(c=>c.find(n=>n.className===selector.slice(1))).find(Boolean)??null;}
        closest(selector){return selector==='.exercise'?ex:null;}
        remove(){const p=this.parentElement;p.children.splice(p.children.indexOf(this),1);this.parentElement=null;}
        focus(){active=this;}
        activate(detail=0){assert.equal(this.tagName,'button');assert.notEqual(this.disabled,true);this.focus();this.onclick({detail});}
    }

    const body=new Element('body'),zone=new Element('div');
    active=body;
    let seed=123456;
    const math=Object.create(Math);
    math.random=()=>{seed=(1664525*seed+1013904223)>>>0;return seed/4294967296;};
    const context={
        Math:math, document:{body,get activeElement(){return active;},createElement:tag=>new Element(tag)},
        setTimeout(fn,delay){timers.push({fn,delay});},
        saveScore(_id,pct){scores.push(pct);},
    };
    runInNewContext(data,context);
    const block=runInNewContext("MODULES.find(m=>m.id==="+moduleId+").blocks.find(b=>b.kind==='drill')",context);
    const api=runInNewContext(helpers+'\n'+source+'\n({exDrill,alphabet:setItems("sparsha"),cv6:CONSONANTS.flatMap(c=>["a","aa","i","ii","u","uu"].map(id=>({dev:c.dev+vow(id).matra,iast:c.iast.replace(/a$/,"")+vow(id).iast})))})',context);
    const expected=new Map((block.set==='cv6'?api.cv6:api.alphabet).map(x=>[x.dev,x.iast]));
    api.exDrill(zone,block,'fixture');
    const find=cls=>zone.find(c=>c.className===cls);
    return {zone,scores,total:block.n,body,
        active:()=>active,external(){const outside=new Element('button');outside.focus();return outside;},
        status:()=>find('quiz-live'),opts:()=>find('opts')?.children,again:()=>zone.find(c=>c.innerHTML==='Ещё подход'),
        answer(){const glyph=find('quizq').innerHTML.match(/<span class="dev">([^<]+)<\/span>/)[1];return expected.get(glyph);},
        tick(){assert.equal(timers.length,1);const t=timers.shift();assert.equal(t.delay,600);t.fn();},
        pending:()=>timers.length,
    };
}
for(const moduleId of [1,3]){
    test('actual syllable trainer module '+moduleId+' announces numbered check and preserves keyboard focus',()=>{
        const f=fixture(moduleId);
        const status=f.status();
        assert.equal(status.getAttribute('role'),'status');
        assert.equal(status.textContent,'');
        assert.equal(f.active(),f.body);
        const answer=f.answer();assert.ok(answer);
        const wrong=f.opts().find(o=>o.textContent!==answer);
        wrong.activate();
        assert.ok(f.opts().every(o=>o.disabled));
        assert.equal(f.pending(),1);
        assert.equal(status.textContent,'Слог 1 из '+f.total+': Неверно. Правильный ответ: '+answer+'.');
        f.tick();
        assert.equal(f.status(),status);
        assert.equal(f.active(),f.opts()[0]);
        for(let i=1;i<f.total;i++){
            const expected=f.answer();assert.ok(expected);
            const correct=f.opts().find(o=>o.textContent===expected);assert.ok(correct);
            correct.activate(i===2?1:0);
            assert.equal(status.textContent,'Слог '+(i+1)+' из '+f.total+': Верно.');
            if(i===1){const external=f.external();f.tick();assert.equal(f.active(),external);}
            else if(i===3){f.zone.isConnected=false;f.tick();assert.equal(f.active(),f.body);f.zone.isConnected=true;}
            else {f.tick();if(i===2)assert.equal(f.active(),f.body);else if(i+1===f.total)assert.equal(f.active(),f.again());else assert.equal(f.active(),f.opts()[0]);}
        }
        assert.deepEqual(f.scores,[Math.round(100*(f.total-1)/f.total)]);
        assert.match(status.textContent,/Готово:/);
        f.again().activate();
        assert.equal(status.textContent,'');
        assert.equal(f.active(),f.opts()[0]);
        assert.equal(f.scores.length,1);
    });
}
test('mouse route still scores actual module without forced focus',()=>{
    const f=fixture(1);
    for(let i=0;i<f.total;i++){
        const expected=f.answer();
        f.opts().find(o=>o.textContent===expected).activate(1);
        f.tick();
        assert.equal(f.active(),f.body);
    }
    assert.deepEqual(f.scores,[100]);
});
test('keyboard correct activation keeps focus after exact 600ms',()=>{
    const f=fixture(3);
    f.opts().find(o=>o.textContent===f.answer()).activate();
    f.tick();
    assert.equal(f.active(),f.opts()[0]);
});
