import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const blade=readFileSync(new URL('../../resources/views/shop/partials/waitlist-vote-script.blade.php',import.meta.url),'utf8');
const script=blade.match(/<script>([\s\S]*?)<\/script>/)[1];
const origin='https://fixture.test';
const reply=(status,type,redirected=false,url=origin+'/vote',data={ok:false})=>({
    status, ok:status>=200&&status<300, redirected,url,
    headers:{get:()=>type}, json:async()=>data,
});

for(const [name,first,login] of [
    ['HTML 503',reply(503,'text/html'),false],
    ['401',reply(401,'application/json'),true],
    ['genuine login redirect',reply(200,'text/html',true,origin+'/login?next=1'),true],
    ['other redirect',reply(200,'text/html',true,origin+'/maintenance'),false],
    ['other JSON redirect',reply(200,'application/json',true,origin+'/maintenance',{ok:true,regions:{card:'synthetic'}}),false],
    ['cross-origin redirect',reply(200,'text/html',true,'https://otherwise.invalid/login'),false],
    ['network failure',null,false],
    ['validation JSON',reply(422,'application/json'),false],
]){
    test('public waitlist: '+name,async()=>{
        let submit, count=2, busy=false, goals=0;
        const requests=[];
        const button={disabled:false,isConnected:true}, slot={value:'evening'};
        const region={
            getAttribute:n=>n==='data-waitlist-slug'?'fixture-course':'card',
            replaceWith:()=>{count=3;},
        };
        const form={
            isConnected:true, closest:s=>s==='[data-waitlist-region]'?region:form,
            querySelector:s=>s==='button[type="submit"]'?button:s==='[name="slot_preference"]'?slot:s==='input[name="_token"]'?{value:'synthetic'}:null,
            setAttribute:()=>{busy=true;},removeAttribute:()=>{busy=false;},
            getAttribute:n=>n==='action'?origin+'/vote':'fixture-goal',
        };
        const window={location:{origin,href:origin+'/online/zhdun'},shopReachGoal:()=>{goals++;}};
        const document={
            querySelectorAll:()=>[region],querySelector:()=>null,
            createElement:()=>({content:{firstElementChild:{}}}),
            addEventListener:(name,fn)=>{if(name==='submit')submit=fn;},
        };
        const fetch=async(url,options)=>{
            requests.push({url,options});
            if(requests.length===1){if(!first)throw Error('offline');return first;}
            return reply(200,'application/json',false,origin+'/vote',{ok:true,regions:{card:'<section></section>'}});
        };
        vm.runInNewContext(script,{window,document,fetch,URL,Promise});
        const click=async()=>{
            submit({target:form,preventDefault:()=>{}});
            await new Promise(resolve=>setImmediate(resolve));
        };
        await click();
        assert.equal(window.location.href,login?'/login':origin+'/online/zhdun');
        assert.equal(count,2);assert.equal(slot.value,'evening');assert.equal(button.disabled,false);assert.equal(busy,false);assert.equal(goals,0);
        if(!login){
            await click();
            assert.equal(count,3);assert.equal(goals,1);assert.equal(requests.length,2);
            assert.equal(requests[0].options.body,requests[1].options.body);
            assert.deepEqual(JSON.parse(requests[1].options.body),{slug:'fixture-course',regions:['card'],slot_preference:'evening'});
        }
    });
}
