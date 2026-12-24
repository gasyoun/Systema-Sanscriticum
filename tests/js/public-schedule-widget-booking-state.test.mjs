import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const script = readFileSync(new URL('../../public/widgets/schedule.js', import.meta.url), 'utf8');

async function fixture() {
    const requests = [];
    let rootHtml = '', wraps = [], click;
    const token = 'fixture-token';
    function makeWrap(token, html) {
        let rendered = '';
        let attrs = { 'data-token': token };
        const wrap = {
            getAttribute(key) { return attrs[key]; },
            setAttribute(key, value) { attrs[key] = value; },
            set innerHTML(markup) {
                rendered = markup;
                const inputTag = markup.match(/<input[^>]+>/)?.[0];
                const buttonTag = markup.match(/<button[^>]+>/)?.[0];
                this.input = inputTag ? { value: inputTag.match(/value="([^"]*)"/)?.[1] || '', disabled: / disabled/.test(inputTag), focus() {} } : null;
                this.btn = buttonTag ? { disabled: / disabled/.test(buttonTag), closest: selector => selector === '.sw-book' ? this : this.btn } : null;
                for (const [key, node] of [['input', this.input], ['btn', this.btn]]) {
                    if (node) node.parentNode = { removeChild: () => { this[key] = null; } };
                }
                this.msg = markup.match(/<span class="sw-book-msg[^"]*">([^<]+)<\/span>/)?.[1] || '';
            },
            get innerHTML() { return rendered; },
            querySelector(selector) {
                if (selector === '.sw-email-input') return this.input;
                if (selector === '.sw-book-msg' && this.msg) return { parentNode: { removeChild: () => { this.msg = ''; } } };
                return null;
            },
            appendChild(node) { this.msg = node.textContent; },
        };
        wrap.innerHTML = html;
        return wrap;
    }
    const root = {
        set innerHTML(value) {
            rootHtml = value;
            wraps = [...value.matchAll(/<div class="sw-book" data-token="([^"]+)">([\s\S]*?)<\/div>/g)].map(m=>makeWrap(m[1],m[2]));
        },
        get innerHTML() { return rootHtml; },
        addEventListener(event, callback) { assert.equal(event, 'click'); click = callback; },
        querySelectorAll(selector) { assert.equal(selector, '.sw-book'); return wraps; },
    };
    const dropdown = () => ({ value: '', appendChild() {}, addEventListener(event, fn) { this.onChange=fn; } });
    const direction = dropdown(), teacher = dropdown();
    const nodes = { 'sw-schedule': root, 'sw-filter-direction': direction, 'sw-filter-teacher': teacher };
    const window = { addEventListener() {} }; window.parent=window;
    runInNewContext(script, {
        document: { currentScript: { dataset: { feedUrl: '/fixture/feed', bookUrl: '/fixture/book' } }, getElementById: id=>nodes[id], createElement:()=>({}) },
        window,
        fetch(url, opts) {
            if (url === '/fixture/feed') {
                assert.equal(opts.credentials, 'omit');
                return Promise.resolve({ ok: true, json: async()=>({ data: [
                    { weekday: 1, title: 'Synthetic one', directions:[{slug:'grammar',name:'Grammar'}], teacher:'Teacher one', bookable:true, book_token:token },
                    { weekday: 1, title: 'Synthetic two', directions:[{slug:'reading',name:'Reading'}], teacher:'Teacher two', bookable:false },
                ] }) });
            }
            assert.equal(url, '/fixture/book');
            assert.equal(opts.method, 'POST');
            return new Promise(resolve => requests.push({ data:JSON.parse(opts.body), finish(ok){resolve({ok,status:ok?200:503});} }));
        },
    });
    await new Promise(resolve=>setImmediate(resolve));
    function select(value) { teacher.value=value; teacher.onChange(); }
    return {
        requests, select, current:()=>wraps[0], count:()=>wraps.length,
        forceClick(btn) { click({target:btn}); },
        submit(email) {
            const w=wraps[0];
            if (w?.input && email !== undefined && !w.input.disabled) w.input.value=email;
            if (w?.btn && !w.btn.disabled) click({target:w.btn});
        },
    };
}
const tick=()=>new Promise(resolve=>setImmediate(resolve));
const email='synthetic@example.invalid';

test('filter away and back retains pending lock and prevents second synthetic request', async()=>{
    const f=await fixture();
    const stale = f.current().btn;
    f.submit(email);
    assert.deepEqual(f.requests[0].data,{book_token:'fixture-token',email});
    f.select('Teacher two');
    assert.equal(f.count(),0);
    f.select('Teacher one');
    assert.equal(f.current().btn.disabled,true);
    f.submit(email);
    f.forceClick(stale);
    f.forceClick(f.current().btn);
    assert.equal(f.requests.length,1);
    f.requests[0].finish(true);
    await tick();
    assert.match(f.current().msg,/Спасибо/);
    assert.equal(f.current().btn,null);
    f.forceClick(stale);
    assert.equal(f.requests.length,1);
    f.select('Teacher two'); f.select('');
    assert.match(f.current().msg,/Спасибо/);
    assert.equal(f.current().input,null);
});

test('hidden synthetic failure retains email and retry after filter reset',async()=>{
    const f=await fixture();
    f.submit(email);
    f.select('Teacher two');
    f.requests[0].finish(false);
    await tick();
    f.select('');
    assert.equal(f.current().input.value,email);
    assert.equal(f.current().btn.disabled,false);
    assert.match(f.current().msg,/Не удалось/);
    f.submit();
    assert.equal(f.requests.length,2);
    assert.deepEqual(f.requests[1].data,{book_token:'fixture-token',email});
    f.requests[1].finish(true); await tick();
    assert.match(f.current().msg,/Спасибо/);
});

test('hidden synthetic success is visible on reset, fresh page starts blank',async()=>{
    const f=await fixture();
    f.submit(email); f.select('Teacher two');
    f.requests[0].finish(true); await tick(); f.select('');
    assert.match(f.current().msg,/Спасибо/);
    assert.equal(f.current().btn,null);
    const fresh=await fixture();
    assert.equal(fresh.current().input.value,'');
    assert.equal(fresh.current().btn.disabled,false);
});

test('synthetic email is safely escaped during rerender and cleared on completion', async()=>{
    const f=await fixture();
    const unusual='fixture"<&>@example.invalid';
    f.submit(unusual);
    assert.equal(f.requests[0].data.email, unusual);
    f.select('Teacher two'); f.select('');
    assert.match(f.current().innerHTML,/value="fixture&quot;&lt;&amp;&gt;@example\.invalid"/u);
    f.requests[0].finish(true); await tick();
    assert.ok(!f.current().innerHTML.includes('example.invalid'));
    f.select('Teacher two'); f.select('');
    assert.ok(!f.current().innerHTML.includes('example.invalid'));
});
