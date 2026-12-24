import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const source = readFileSync(new URL('../../public/lila/gate.js', import.meta.url), 'utf8');

async function fixture({ authed=false, localUsed=0, serverUsed=0 }={}) {
    const calls=[], listeners={}, observers=[];
    let overlay, style;
    const exercise = { id:'synthetic-exercise' };
    const document = {
        activeElement: exercise,
        getElementById(id) { return id === 'sgx-gate-style' ? style : null; },
        querySelector(selector) { return selector === '.sgx-gate' ? overlay : null; },
        head: { appendChild(el) { style=el; } },
        body: { style: {}, appendChild(el) { overlay=el; el.isConnected=true; } },
        createElement(tag) {
            const attrs={}, el = { tag, attrs, isConnected:false,
                setAttribute(key,value) { attrs[key]=value; },
                querySelectorAll(selector) { assert.equal(selector,'a[href]'); return this.links; },
                contains(node) { return this.links?.includes(node) || false; },
                set innerHTML(markup) {
                    this.html=markup;
                    this.links=[...markup.matchAll(/<a class="([^"]+)" href="([^"]+)">([^<]+)<\/a>/g)].map(m=>({ href:m[2], label:m[3], focus(){document.activeElement=this;} }));
                },
            };
            return el;
        },
        addEventListener(type, fn, capture) { (listeners[type] ??= []).push({fn,capture}); },
    };
    const storage={ sgx_plays_v2: JSON.stringify({sort:localUsed}) };
    runInNewContext(source,{
        document,
        location:{pathname:'/lila/sort/fixture/'},
        localStorage:{ getItem(key){return storage[key]??null;}, setItem(key,value){storage[key]=value;} },
        MutationObserver: class { constructor(cb){observers.push(cb);} observe(){} },
        fetch(url, opts) {
            assert.equal(opts.method??'GET','GET');
            assert.equal(opts.body,undefined);
            calls.push(url);
            if(url==='/api/games/auth') return Promise.resolve({ok:true,json:async()=>({authenticated:authed})});
            assert.equal(url,'/api/games/budget?family=sort');
            return Promise.resolve({ok:true,json:async()=>({authenticated:false,used:serverUsed,free:5})});
        },
    });
    await new Promise(resolve=>setImmediate(resolve));
    function key(key, shiftKey=false) {
        let prevented=false;
        for(const {fn,capture} of listeners.keydown??[]) { assert.equal(capture,true); fn({key,shiftKey,preventDefault(){prevented=true;}}); }
        return prevented;
    }
    return { document, exercise, overlay, calls, key, listeners, observers };
}
test('spent local budget opens named dialog and focuses existing registration link', async()=>{
    const f=await fixture({localUsed:5});
    assert.deepEqual(f.calls,['/api/games/auth']);
    assert.equal(f.overlay.attrs.role,'dialog');
    assert.equal(f.overlay.attrs['aria-modal'],'true');
    assert.equal(f.overlay.attrs['aria-labelledby'],'sgx-gate-title');
    assert.match(f.overlay.html,/<h2 id="sgx-gate-title">Понравилось\?<\/h2>/);
    assert.deepEqual(f.overlay.links.map(l=>l.href),['/online/konsultaciya','/login']);
    assert.equal(f.document.activeElement,f.overlay.links[0]);
});
test('keyboard wraps both ways and stays within existing modal links', async()=>{
    const f=await fixture({serverUsed:5});
    assert.deepEqual(f.calls,['/api/games/auth','/api/games/budget?family=sort']);
    const [first,last]=f.overlay.links;
    assert.equal(f.key('Tab'),false); // Browser handles normal first-to-last.
    assert.equal(f.key('Tab',true),true);
    assert.equal(f.document.activeElement,last);
    assert.equal(f.key('Tab'),true);
    assert.equal(f.document.activeElement,first);
    f.document.activeElement=f.exercise;
    assert.equal(f.key('Tab'),true);
    assert.equal(f.document.activeElement,first);
    assert.equal(f.key('Escape'),false); // No change to existing non-dismissible wall.
    assert.equal(f.key('Enter'),false);
    f.overlay.isConnected=false;
    assert.equal(f.key('Tab',true),false); // No trap if removed by host.
});
test('authenticated or remaining budget installs no modal keyboard trap',async()=>{
    for(const opts of [{authed:true,localUsed:5},{serverUsed:4}]){
        const f=await fixture(opts);
        assert.equal(f.overlay,undefined);
        assert.equal(f.document.activeElement,f.exercise);
        assert.equal(f.key('Tab'),false);
    }
});
