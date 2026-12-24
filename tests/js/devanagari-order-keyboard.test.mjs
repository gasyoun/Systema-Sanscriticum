import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const app=readFileSync(new URL('../../public/interactive/devanagari-de7107/app.js',import.meta.url),'utf8');
const data=readFileSync(new URL('../../public/interactive/devanagari-de7107/data.js',import.meta.url),'utf8');
const helpers=app.slice(app.indexOf('function $(sel'),app.indexOf('/* случайный слог'));
const source=app.slice(app.indexOf('function exOrder('),app.indexOf('/* --- пропись-упражнение --- */'));
let focused;
class Element {
    constructor(tag){this.tagName=tag;this.children=[];this.attrs=new Map();this.style={};this.textContent='';}
    appendChild(child){this.children.push(child);return child;}
    setAttribute(name,val){this.attrs.set(name,val);}
    getAttribute(name){return this.attrs.get(name)??null;}
    contains(child){return this===child || this.children.some(c=>c.contains(child));}
    set innerHTML(val){
        if(focused && this.children.some(c=>c.contains(focused)))focused=null;
        this.html=val;this.textContent=val.replace(/<[^>]*>/g,'');this.children=[];
    }
    get innerHTML(){return this.html??'';}
    find(fn){return fn(this)?this:this.children.map(c=>c.find(fn)).find(Boolean);}
    focus(){focused=this;}
    animate(){this.animated=true;}
    activate(detail=0){assert.equal(this.tagName,'button');assert.notEqual(this.disabled,true);this.focus();this.onclick({detail});}
}
function fixture(){
    focused=null;
    const zone=new Element('div');
    const scores=[];
    const context={document:{createElement:tag=>new Element(tag)},saveScore:(_id,pct)=>scores.push(pct)};
    runInNewContext(data,context);
    const api=runInNewContext(helpers+'\n'+source+'\n({exOrder,seq:SETS.varnamala.map(resolve)})',context);
    api.exOrder(zone,{},'fixture');
    const find=cls=>zone.find(c=>c.className===cls);
    return {zone,scores,seq:api.seq,progress:()=>find('lede'),pool:()=>find('orderpool'),hint:()=>zone.find(c=>c.className==='btn ghost'),restart:()=>zone.find(c=>c.innerHTML==='Заново')};
}
test('alphabet order keyboard wrong feedback and complete/restart focus',()=>{
    const f=fixture();
    const progress=f.progress();
    const length=f.seq.length;
    assert.ok(length>30);
    assert.equal(progress.getAttribute('role'),'status');
    assert.match(progress.textContent,new RegExp('№1 из '+length));
    const wrong=f.pool().children.find(c=>c.innerHTML!==f.seq[0].dev);
    wrong.activate();
    assert.equal(wrong.animated,true);
    assert.equal(focused,wrong);
    assert.equal(f.progress(),progress);
    assert.match(progress.textContent,/^Неверно\./);
    assert.ok(!progress.textContent.includes(f.seq[0].dev));
    assert.deepEqual(f.scores,[]);
    const hint=f.hint();
    hint.activate(1);
    assert.equal(hint.disabled,true);
    assert.equal(hint.textContent,'№1: '+f.seq[0].iast);
    assert.ok(!progress.textContent.includes(f.seq[0].dev));
    for(let i=0;i<length;i++){
        const correct=f.pool().children.find(c=>c.innerHTML===f.seq[i].dev);
        assert.ok(correct,'current actual sequence entry '+i);
        correct.activate();
        assert.equal(f.progress(),progress,'live region persists across steps');
        assert.match(progress.textContent,/^Верно\./);
        if(i+1<length){
            assert.equal(focused,f.pool().children[0]);
            assert.match(progress.textContent,new RegExp('№'+(i+2)+' из '+length));
            assert.equal(f.hint().disabled,undefined);
        }else{
            assert.equal(focused,f.restart());
            assert.match(progress.textContent,/пройден полностью/);
        }
    }
    assert.deepEqual(f.scores,[100]);
    f.restart().activate();
    assert.equal(focused,f.pool().children[0]);
    assert.match(progress.textContent,new RegExp('№1 из '+length));
    assert.deepEqual(f.scores,[100]);
});
test('mouse correct response does not force keyboard focus',()=>{
    const f=fixture();
    const correct=f.pool().children.find(c=>c.innerHTML===f.seq[0].dev);
    correct.activate(1);
    assert.equal(focused,null,'mouse path does not force focus');
    assert.match(f.progress().textContent,/№2 из/);
    assert.deepEqual(f.scores,[]);
});

test('keyboard correct activation keeps focus on a new native choice',()=>{
    const f=fixture();
    const progress=f.progress();
    const correct=f.pool().children.find(c=>c.innerHTML===f.seq[0].dev);
    correct.activate(0);
    assert.equal(focused,f.pool().children[0]);
    assert.equal(f.progress(),progress);
    assert.match(progress.textContent,/№2 из/);
});
