import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const app=readFileSync(new URL('../../public/interactive/devanagari-de7107/app.js',import.meta.url),'utf8');
const data=readFileSync(new URL('../../public/interactive/devanagari-de7107/data.js',import.meta.url),'utf8');
const helpers=app.slice(app.indexOf('function $(sel'),app.indexOf('/* случайный слог'));
const voice=app.slice(app.indexOf('/* ---------- озвучка ---------- */'),app.indexOf('/* ---------- состояние и прогресс ---------- */'));
const source=app.slice(app.indexOf('var MINPAIRS ='),app.indexOf('/* --- конструктор слов --- */'));
function fixture({supported=true,available=false}={}){
    const fixtureVoice={lang:'hi-IN',name:'Hindi fixture'};
    let voices=available?[fixtureVoice]:[];
    const media=[],scores=[],timers=[];
    let active;
    const fakeSpeech={
        getVoices:()=>voices,
        cancel(){},
        speak(utterance){assert.equal(utterance.voice,fixtureVoice);media.push(utterance.text);},
    };
    class Element {
        constructor(tag){this.tagName=tag;this.children=[];this.classes=new Set();this.style={};this.textContent='';this.classList={add:name=>this.classes.add(name)};}
        set innerHTML(val){this.html=val;this.textContent=val.replace(/<[^>]*>/g,'');this.children=[];}
        get innerHTML(){return this.html??'';}
        appendChild(child){this.children.push(child);return child;}
        find(fn){return fn(this)?this:this.children.map(c=>c.find(fn)).find(Boolean);}
        focus(){active=this;}
        activate(detail=0){assert.equal(this.tagName,'button');this.focus();this.onclick({detail});}
    }
    const zone=new Element('div');
    const window=supported?{speechSynthesis:fakeSpeech}:{};
    const context={
        window,speechSynthesis:fakeSpeech,
        SpeechSynthesisUtterance:class{constructor(text){this.text=text;}},
        document:{createElement:tag=>new Element(tag)},
        setTimeout(fn,delay){timers.push({fn,delay});},
        saveScore(_id,pct){scores.push(pct);},
    };
    runInNewContext(data,context);
    const exListen=runInNewContext(helpers+'\n'+voice+'\n'+source+'\nexListen',context);
    exListen(zone,{},'fixture');
    const button=text=>zone.find(c=>c.tagName==='button'&&c.innerHTML===text);
    return {zone,media,scores,timers,active:()=>active,button,opts:()=>zone.find(c=>c.className==='opts')?.children,
        loadVoice(notify){voices=[fixtureVoice];if(notify)fakeSpeech.onvoiceschanged();},
        tick(delay){assert.equal(timers.length,1);const t=timers.shift();assert.equal(t.delay,delay);t.fn();},
    };
}
test('supported speech can retry while missing and recover after delayed voice without autoplay',()=>{
    const f=fixture();
    const label='Проверить голос ещё раз';
    assert.ok(f.button(label));
    assert.equal(f.opts(),undefined);
    assert.deepEqual(f.media,[]);
    assert.equal(f.timers.length,0);
    for(let i=0;i<2;i++){
        f.button(label).activate();
        assert.equal(f.zone.children.length,1);
        assert.equal(f.active(),f.button(label));
        assert.equal(f.timers.length,0);
    }
    f.loadVoice(true);
    assert.ok(f.button(label),'voice event alone must not start audio or replace UI');
    assert.equal(f.timers.length,0);
    f.button(label).activate();
    assert.equal(f.button(label),undefined);
    assert.equal(f.active(),f.button('🔊 Играть'));
    assert.equal(f.opts().length,2);
    assert.equal(f.timers.length,0,'retry success waits for explicit Play');
    assert.deepEqual(f.media,[]);
    f.button('🔊 Играть').activate();
    assert.equal(f.media.length,1);
    for(let i=0;i<8;i++){
        const target=f.media.at(-1);
        f.opts().find(o=>o.textContent===target).activate();
        f.tick(800);
        if(i<7)f.tick(300);
    }
    assert.deepEqual(f.scores,[100]);
    assert.deepEqual(f.timers,[]);
});
test('explicit retry refreshes voice list even if event has not fired',()=>{
    const f=fixture();
    f.loadVoice(false);
    f.button('Проверить голос ещё раз').activate(1);
    assert.ok(f.button('🔊 Играть'));
    assert.equal(f.timers.length,0);
    assert.deepEqual(f.media,[]);
});
test('initial available voice keeps normal autoplay timing, unsupported browser has no retry',()=>{
    const f=fixture({available:true});
    assert.ok(f.button('🔊 Играть'));
    assert.equal(f.timers.length,1);
    f.tick(300);
    assert.equal(f.media.length,1);
    const unsupported=fixture({supported:false});
    assert.equal(unsupported.button('Проверить голос ещё раз'),undefined);
    assert.equal(unsupported.opts(),undefined);
    assert.match(unsupported.zone.innerHTML,/В системе нет голоса хинди — упражнение недоступно/);
    assert.equal(unsupported.timers.length,0);
    assert.deepEqual(unsupported.media,[]);
});
