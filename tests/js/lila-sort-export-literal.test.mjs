import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const generator = readFileSync(new URL('../../public/lila/sort/generator/index.html', import.meta.url), 'utf8');
const engine = readFileSync(new URL('../../public/lila/sort/engine.js', import.meta.url), 'utf8');
const esc = generator.slice(generator.indexOf('  function esc('),generator.indexOf('  function groupBlock('));
const exporter = generator.slice(generator.indexOf('  function exportHtml('),generator.indexOf('  function readExportAsset('));
const copy = generator.slice(generator.indexOf('  function copyJson('),generator.indexOf('  document.getElementById("add-group")'));
test('offline sorting export round-trips literal markup and comparisons as inert JSON',()=>{
    const config={
        task:'Сравните < и </script>',
        feedback:'Пример <!-- маркер -->',
        groups:[
            {label:'<группа>',sub:'1 < 2',items:[{text:'</script>',hint:'<script>'}]},
            {label:'Обычный текст',items:[{text:'a < b',hint:'अ'}]},
        ],
    };
    const exportHtml=runInNewContext(esc+'\n'+exporter+'\nexportHtml',{lastConfig:config});
    // Real engine source is embedded, but the test intercepts its mount so no
    // real exercise/DOM/network is started. Only inert text fixtures are used.
    const js=engine+'\nSortExercise.mount = function (target, cfg) { capture(cfg); };';
    const html=exportHtml('body{}',js);
    const closes=html.match(/<\/script\s*>/gi)||[];
    assert.equal(closes.length,1,'authored text must not prematurely close the script');
    const script=html.match(/<script>([\s\S]*?)<\/script>/i)?.[1];
    let captured;
    const context={document:{getElementById:()=>({})},capture:cfg=>{captured=JSON.parse(JSON.stringify(cfg));}};
    context.window=context;
    runInNewContext(script,context);
    assert.deepEqual(captured,config);
    assert.match(html,/&lt;\/script&gt;<\/title>/);
    assert.match(copy,/JSON\.stringify\(lastConfig, null, 2\)/,'copy remains raw JSON');
});
