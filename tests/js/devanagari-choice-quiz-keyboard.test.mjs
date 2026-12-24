import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const app=readFileSync(new URL('../../public/interactive/devanagari-de7107/app.js',import.meta.url),'utf8');
const data=readFileSync(new URL('../../public/interactive/devanagari-de7107/data.js',import.meta.url),'utf8');
const css=readFileSync(new URL('../../public/interactive/devanagari-de7107/course.css',import.meta.url),'utf8');
const helpers=app.slice(app.indexOf('function $(sel'),app.indexOf('/* случайный слог'));
const source=app.slice(app.indexOf('function exQuiz('),app.indexOf('/* --- флеш-карточки --- */'));
function fixture(callback=false){
    const attrs=new Map(),timers=[],scores=[],callbacks=[];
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
    const body=new Element('body'),ex=new Element('section'),zone=new Element('div');
    ex.appendChild(zone);
    const oldBest=new Element('div');oldBest.className='exscore';oldBest.innerHTML='synthetic prior best';ex.appendChild(oldBest);
    active=body;
    const context={
        document:{body,get activeElement(){return active;},createElement:tag=>new Element(tag)},
        setTimeout(fn,delay){timers.push({fn,delay});},
        state:{scores:{}},
        saveScore(id,pct){scores.push(pct);context.state.scores[id]=pct;},
    };
    runInNewContext(data,context);
    const q=runInNewContext("MODULES.find(m=>m.id===0).blocks.find(b=>b.kind==='quiz'&&b.fixed)",context);
    const api=runInNewContext(helpers+'\n'+source+'\n({exQuiz,runChoiceQuiz})',context);
    if(callback)api.runChoiceQuiz(zone,q.fixed.slice(),'fixture',pct=>callbacks.push(pct));
    else api.exQuiz(zone,q,'fixture');
    const find=cls=>zone.find(c=>c.className===cls);
    return {zone,ex,scores,callbacks,questions:q.fixed,timers,body,
        active:()=>active,external(){const outside=new Element('button');outside.focus();return outside;},
        status:()=>find('quiz-live'),opts:()=>find('opts')?.children,again:()=>zone.find(c=>c.innerHTML==='Ещё раз'),
        tick(){assert.equal(timers.length,1);const t=timers.shift();assert.equal(t.delay,700);t.fn();},
    };
}
test('actual module quiz announces visible answer after choice and restores keyboard focus after 700ms',()=>{
    const f=fixture();
    assert.equal(f.questions.length,4);
    const status=f.status();
    assert.equal(status.getAttribute('role'),'status');
    assert.equal(status.textContent,'');
    assert.equal(f.active(),f.body);
    const wrong=f.opts().find((_,i)=>i!==f.questions[0].a);
    wrong.activate();
    assert.equal(status.textContent,'Вопрос 1. Неверно. Правильный ответ: '+f.questions[0].opts[f.questions[0].a]+'.');
    assert.ok(f.opts().every(o=>o.disabled));
    assert.equal(f.timers.length,1);
    f.tick();
    assert.equal(f.status(),status);
    assert.equal(f.active(),f.opts()[0]);
    assert.match(status.textContent,/Неверно/);
    f.opts()[f.questions[1].a].activate();
    assert.equal(status.textContent,'Вопрос 2. Верно.');
    const external=f.external();
    f.tick();
    assert.equal(f.active(),external,'must not steal focus moved outside during delay');
    f.opts()[f.questions[2].a].activate(1);
    assert.equal(status.textContent,'Вопрос 3. Верно.','consecutive correct responses announce distinct text');
    f.tick();
    assert.equal(f.active(),f.body,'mouse path does not force focus');
    f.opts()[f.questions[3].a].activate();
    f.tick();
    assert.equal(f.active(),f.again());
    assert.match(status.textContent,/Готово: 3 из 4 \(75%\)/);
    assert.deepEqual(f.scores,[75]);
    assert.equal(f.ex.children.filter(c=>c.className==='exscore').length,1);
    f.again().activate();
    assert.equal(f.active(),f.opts()[0]);
    assert.equal(status.textContent,'');
    assert.deepEqual(f.scores,[75]);
    assert.match(css,/\.quiz-live\s*\{[^}]*position:\s*absolute;[^}]*clip:\s*rect\(0, 0, 0, 0\)/);
});
test('actual keyboard rebuild retains focus; detached zone must not restore it',()=>{
    const f=fixture(true);
    f.opts()[f.questions[0].a].activate();
    f.tick();
    assert.equal(f.active(),f.opts()[0]);
    f.opts()[f.questions[1].a].activate();
    f.zone.isConnected=false;
    f.tick();
    assert.equal(f.active(),f.body);
    f.zone.isConnected=true;
    for(let i=2;i<f.questions.length;i++){
        f.opts()[f.questions[i].a].activate();
        f.tick();
    }
    assert.deepEqual(f.callbacks,[100]);
    assert.deepEqual(f.scores,[100]);
});
test('mouse route still preserves 700ms delay and score callback',()=>{
    const f=fixture(true);
    for(let i=0;i<f.questions.length;i++){
        f.opts()[f.questions[i].a].activate(1);
        assert.equal(f.timers.length,1);
        f.tick();
        assert.equal(f.active(),f.body);
    }
    assert.deepEqual(f.callbacks,[100]);
    assert.deepEqual(f.scores,[100]);
});
