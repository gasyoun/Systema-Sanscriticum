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

test('two waitlist controls for the same course share one pending request, with retry after a failure', async () => {
    const requests = [];
    const updated = [];
    const controls = [];
    let submit;
    let goals = 0;
    const window = { location: { origin, href: origin + '/course' }, shopReachGoal: () => { goals++; } };
    const document = {
        querySelectorAll: () => controls.map(control => control.region),
        querySelector: () => null,
        createElement: () => ({ content: { firstElementChild: {} } }),
        addEventListener(name, callback) { if (name === 'submit') submit = callback; },
    };
    function control(slug, part, choice) {
        const button = { disabled: false, isConnected: true };
        const region = {
            getAttribute: name => name === 'data-waitlist-slug' ? slug : part,
            replaceWith: () => { updated.push([slug, part]); },
        };
        let busy = false;
        const form = {
            isConnected: true,
            closest: selector => selector === '[data-waitlist-region]' ? region : form,
            querySelector: selector => ({
                'button[type="submit"]': button,
                '[name="slot_preference"]': { value: choice },
                'input[name="_token"]': { value: 'synthetic' },
            })[selector] ?? null,
            setAttribute(name, value) { if (name === 'aria-busy') busy = value === 'true'; },
            removeAttribute(name) { if (name === 'aria-busy') busy = false; },
            getAttribute: name => name === 'action' ? origin + '/vote' : 'fixture-goal',
        };
        const value = { form, button, region, isBusy: () => busy };
        controls.push(value);
        return value;
    }
    const hero = control('synthetic-a', 'hero', 'evening');
    const box = control('synthetic-a', 'course', 'day');
    const other = control('synthetic-b', 'card', 'morning');
    const fetch = (_url, options) => new Promise((resolve, reject) => {
        requests.push({ data: JSON.parse(options.body), resolve, reject });
    });
    vm.runInNewContext(script, { window, document, fetch, URL, Promise });
    const click = ({ form }) => submit({ target: form, preventDefault() {} });
    const tick = () => new Promise(resolve => setImmediate(resolve));

    click(hero);
    click(box);
    click(other);
    assert.deepEqual(requests.map(request => request.data.slug), ['synthetic-a', 'synthetic-b']);
    assert.equal(hero.button.disabled, true);
    assert.equal(hero.isBusy(), true);
    assert.equal(other.button.disabled, true);

    requests[0].reject(new Error('offline'));
    await tick();
    assert.equal(hero.button.disabled, false);
    assert.equal(hero.isBusy(), false);
    assert.equal(other.button.disabled, true);
    assert.deepEqual(updated, []);
    click(box);
    assert.deepEqual(requests[2].data, { slug: 'synthetic-a', regions: ['hero', 'course'], slot_preference: 'day' });

    requests[2].resolve(reply(200, 'application/json', false, origin + '/vote', {
        ok: true, regions: { hero: '<section></section>', course: '<section></section>' },
    }));
    requests[1].resolve(reply(200, 'application/json'));
    await tick();
    assert.deepEqual(updated, [['synthetic-a', 'hero'], ['synthetic-a', 'course']]);
    assert.equal(goals, 1);
    assert.equal(box.button.disabled, false);
    assert.equal(other.button.disabled, false);
});
