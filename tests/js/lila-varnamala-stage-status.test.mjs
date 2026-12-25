import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const dataSource = readFileSync(new URL('../../public/lila/varnamala/data.js', import.meta.url), 'utf8');
const engineSource = readFileSync(new URL('../../public/lila/varnamala/engine.js', import.meta.url), 'utf8');
const css = readFileSync(new URL('../../public/lila/varnamala/engine.css', import.meta.url), 'utf8');
class Element {
    constructor() {
        this.children = [];
        this.attributes = new Map();
        this.events = {};
        this.dataset = {};
        this.classes = new Set();
        this.classList = {
            add: (...names) => names.forEach((name) => this.classes.add(name)),
            remove: (...names) => names.forEach((name) => this.classes.delete(name)),
            toggle: (name, force = !this.classes.has(name)) => {
                if (force) this.classes.add(name);
                else this.classes.delete(name);
                return force;
            },
        };
    }

    appendChild(child) { this.children.push(child); }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    removeAttribute(name) { this.attributes.delete(name); }
    getAttribute(name) { return this.attributes.get(name) ?? null; }
    addEventListener(type, handler) { this.events[type] = handler; }
    querySelectorAll(selector) {
        return this.children.filter((child) => child.className === selector.slice(1));
    }
}

for (const locale of ['ru','en']) {
  test('Varnamala announces localized stage without revealing locked word '+locale,()=>{
    const roles={};
    const root=new Element();
    root.querySelector=selector=>roles[selector.match(/"([^"]+)"/)[1]]??=new Element();
    const window={};
    const sandbox={window,document:{createElement:()=>new Element()},setTimeout:()=>0};
    runInNewContext(dataSource,sandbox);
    runInNewContext(engineSource,sandbox);
    const api=window.VarnamalaPilot.mount(root,{locale});
    assert.match(root.innerHTML,/<p class="vm-stage-status" data-role="stage-status" role="status" aria-atomic="true"><\/p>/);
    assert.match(css,/\.vm-stage-status\s*\{[^}]*position:\s*absolute;[^}]*clip:\s*rect\(0, 0, 0, 0\)/);
    function check(stage,index=0,lang=locale){
        const item=window.VARNAMALA_PILOT.aksaras[index];
        const unlocked=stage===3;
        assert.equal(api.getState().stage,stage);
        assert.equal(api.getState().idx,index);
        const status=roles['stage-status'].textContent;
        const expected=lang==='ru'
          ? 'Акшара '+item.iast+'. Касаний: '+stage+' из 3. '+(unlocked?'Слово открыто.':'Слово закрыто.')
          : 'Akṣara '+item.iast+'. Taps: '+stage+' of 3. '+(unlocked?'Word unlocked.':'Word locked.');
        assert.equal(status,expected);
        const action=unlocked?(lang==='ru'?'Начать заново':'Start again'):(lang==='ru'?'Тронуть':'Poke');
        assert.equal(roles.canvas.getAttribute('aria-label'),action+': '+item.iast);
        assert.equal(roles['btn-poke'].getAttribute('aria-label'),(lang==='ru'?'Тронуть':'Poke')+': '+item.iast+(unlocked?' — '+action:''));
        for(const role of ['card-word','card-meta','card-gloss'])assert.equal(roles[role].getAttribute('aria-hidden'),unlocked?null:'true');
        if(!unlocked) {
          assert.ok(!status.includes(item.word.devanagari));
          assert.ok(!status.includes(item.word.iast));
          assert.ok(!status.includes(item.word[lang==='ru'?'translation_ru':'translation_en']));
        }
    }
    check(0);
    for(let stage=1;stage<=3;stage++){
        for(const repeat of [false,true]){
            let prevented=false;
            roles.canvas.events.keydown({key:stage===2?' ':'Enter',repeat,preventDefault(){prevented=true;}});
            assert.equal(prevented,true);
            check(stage);
        }
    }
    for(const [key,repeat,expected] of [['Enter',true,true],['Enter',false,false],[' ',true,false],['Tab',true,false]]){
        let prevented=false;
        roles['btn-poke'].events.keydown({key,repeat,preventDefault(){prevented=true;}});
        assert.equal(prevented,expected);
        check(3);
    }
    roles['btn-poke'].events.click(); check(0);
    roles['btn-next'].events.click(); check(0,1);
    roles.strip.children[0].events.click(); check(0);
    roles['btn-poke'].events.click(); check(1);
    const other=locale==='ru'?'en':'ru';
    api.setLocale(other); check(1,0,other);
  });
}
