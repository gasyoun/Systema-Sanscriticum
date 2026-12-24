import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const html=readFileSync(new URL('../../public/lila/roots/ru-faces/index.html',import.meta.url),'utf8');
const data=readFileSync(new URL('../../public/lila/roots/data.js',import.meta.url),'utf8');
const inline=html.match(/<script>([\s\S]*?)<\/script>/)[1];

function fixture({locale='ru',hasLocale=true,hasData=true,hasEngine=true,empty=false}={}){
    const mounted=[];
    const elements={};
    for(const id of ['pg-h1','pg-about','locale-toggle','app','roots-load-status','roots-retry']){
        if(html.includes('id="'+id+'"'))elements[id]={ hidden:html.match(new RegExp('id="'+id+'"[^>]*>'))?.[0].includes('hidden')??false,textContent:'',addEventListener(event,fn){this[event]=fn;} };
    }
    let reloads=0;
    const context={document:{getElementById:id=>elements[id]},location:{reload(){reloads++;}}};
    context.window=context;
    if(hasLocale)context.SgxLocale={pick:(dictionary,key)=>dictionary[locale][key],renderToggle(){}};
    if(hasEngine)context.MatchExercise={mount:(node,cfg)=>mounted.push([node,cfg])};
    if(hasData)runInNewContext(data,context);
    if(empty)context.ROOT_BANDS={top25:[]};
    runInNewContext(inline,context);
    return {elements,mounted,context,reloads:()=>reloads};
}

for(const locale of ['ru','en'])for(const unavailable of [{hasData:false},{hasEngine:false},{empty:true}]){
  test(`missing dependency ${locale} ${JSON.stringify(unavailable)} has localized retry instead of empty drill`,()=>{
        const f=fixture({locale,...unavailable});
        const status=f.elements['roots-load-status'],retry=f.elements['roots-retry'];
        assert.equal(status.hidden,false);
        assert.equal(retry.hidden,false);
        assert.match(status.textContent,locale==='ru'?/Не удалось/:/Unable to load/);
        assert.match(retry.textContent,locale==='ru'?/Повторить/:/Retry/);
        assert.equal(f.mounted.length,0);
        retry.click();
        assert.equal(f.reloads(),1);
  });
}
test('healthy drill uses exactly actual 25 root pairs and optional locale fallback',()=>{
    for(const options of [{locale:'ru'},{locale:'en'},{hasLocale:false}]){
        const f=fixture(options);
        assert.equal(f.mounted.length,1);
        assert.equal(f.mounted[0][0],f.elements.app);
        const cfg=f.mounted[0][1];
        assert.equal(cfg.pairs.length,25);
        assert.equal(cfg.acceptIdenticalLeftText,true);
        assert.equal(cfg.shuffle,true);
        for(let i=0;i<25;i++){
            const row=f.context.ROOT_BANDS.top25[i];
            assert.equal(cfg.pairs[i].left.text,row.gloss_ru);
            assert.equal(cfg.pairs[i].right.text,row.iast);
            assert.equal(cfg.pairs[i].right.hint,row.top_form);
        }
        if(f.elements['roots-load-status'])assert.equal(f.elements['roots-load-status'].hidden,true);
        if(f.elements['roots-retry'])assert.equal(f.elements['roots-retry'].hidden,true);
        assert.equal(f.reloads(),0);
    }
});
