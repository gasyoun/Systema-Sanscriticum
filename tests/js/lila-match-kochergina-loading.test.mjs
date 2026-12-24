import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const html=readFileSync(new URL('../../public/lila/match/kochergina-l1/index.html',import.meta.url),'utf8');
const inline=html.match(/<script>([\s\S]*?)<\/script>/)[1];

function fixture({locale='ru',hasLocale=true,engine=true}={}){
    const mounted=[],elements={};
    for(const id of ['locale-toggle','app','match-load-status','match-retry']){
        if(html.includes('id="'+id+'"'))elements[id]={ hidden:html.match(new RegExp('id="'+id+'"[^>]*>'))?.[0].includes('hidden')??false,textContent:'',addEventListener(event,fn){this[event]=fn;} };
    }
    let reloads=0;
    const context={document:{getElementById:id=>elements[id]},location:{reload(){reloads++;}}};
    context.window=context;
    // Real Window.status is a DOMString, not an ordinary element variable.
    let nativeStatus='';
    Object.defineProperty(context,'status',{get(){return nativeStatus;},set(value){nativeStatus=String(value);}});
    if(hasLocale)context.SgxLocale={pick:(dictionary,key)=>dictionary[locale][key],renderToggle(){}};
    if(engine)context.MatchExercise={mount:(node,cfg)=>mounted.push([node,cfg])};
    runInNewContext(inline,context);
    return {elements,mounted,reloads:()=>reloads,nativeStatus};
}
for(const locale of ['ru','en']){
    test('Kochergina '+locale+' engine failure offers localized native retry',()=>{
        const f=fixture({locale,engine:false});
        const status=f.elements['match-load-status'],retry=f.elements['match-retry'];
        assert.equal(status.hidden,false);
        assert.equal(retry.hidden,false);
        assert.match(status.textContent,locale==='ru'?/Не удалось/:/Unable to load/);
        assert.match(retry.textContent,locale==='ru'?/Повторить/:/Retry/);
        assert.equal(f.nativeStatus,'');
        assert.equal(f.mounted.length,0);
        retry.click();
        assert.equal(f.reloads(),1);
    });
}
test('healthy exercise keeps original 20 pairs and optional locale behavior',()=>{
    let russian;
    for(const options of [{locale:'ru'},{locale:'en'},{hasLocale:false}]){
        const f=fixture(options);
        assert.equal(f.mounted.length,1);
        assert.equal(f.mounted[0][0],f.elements.app);
        const cfg=f.mounted[0][1];
        assert.equal(cfg.pairs.length,20);
        assert.deepEqual(cfg.pairs.map(row=>row.left.text).join(','),'ka,kha,ca,ta,na,bha,kaṭa,dama,kaja,dhana,khana,nakha,gaja,pada,gaṇa,patha,gata,bhaga,jana,mama');
        const pairs=JSON.parse(JSON.stringify(cfg.pairs));
        if(!russian)russian=pairs;
        else assert.deepEqual(pairs,russian);
        if(f.elements['match-load-status'])assert.equal(f.elements['match-load-status'].hidden,true);
        if(f.elements['match-retry'])assert.equal(f.elements['match-retry'].hidden,true);
        assert.equal(f.reloads(),0);
    }
});
