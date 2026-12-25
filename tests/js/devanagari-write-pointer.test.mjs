import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const app=readFileSync(new URL('../../public/interactive/devanagari-de7107/app.js',import.meta.url),'utf8');
const css=readFileSync(new URL('../../public/interactive/devanagari-de7107/course.css',import.meta.url),'utf8');
const helpers=app.slice(app.indexOf('function $(sel'),app.indexOf('/* случайный слог'));
const source=app.slice(app.indexOf('function makeWriteCanvas('),app.indexOf('function openWriteTrainer('));

function fixture(){
    const globals=[];
    class Element {
        constructor(tag){
            this.tagName=tag;this.children=[];this.events=new Map();this.classes=new Set();
            this.style={};this.textContent='';this.strokes=[];this.glyphs=[];this.clearCount=0;this.capture=null;
            this.classList={add:flag=>this.classes.add(flag),remove:flag=>this.classes.delete(flag),contains:flag=>this.classes.has(flag)};
            if(tag==='canvas'){
                const node=this;
                this.ctx={
                    clearRect(){node.clearCount++;},fillRect(){},strokeRect(){},
                    beginPath(){this.path=[];},moveTo(x,y){this.path.push([x,y]);},lineTo(x,y){this.path.push([x,y]);},
                    stroke(){if(this.strokeStyle==='#2b2620')node.strokes.push({path:this.path,width:this.lineWidth});},
                    fillText(value){node.glyphs.push(value);},
                };
            }
        }
        set className(value){this.classes=new Set(value.split(/\s+/).filter(Boolean));}
        get className(){return [...this.classes].join(' ');}
        set innerHTML(val){this.html=val;this.textContent=val.replace(/<[^>]*>/g,'');this.children=[];}
        get innerHTML(){return this.html??'';}
        appendChild(child){this.children.push(child);return child;}
        find(fn){return fn(this)?this:this.children.map(c=>c.find(fn)).find(Boolean);}
        querySelectorAll(selector){return this.children.filter(c=>c.classList.contains(selector.slice(1)));}
        addEventListener(type,fn){this.events.set(type,fn);}
        getContext(type){assert.equal(type,'2d');return this.ctx;}
        getBoundingClientRect(){return {left:10,top:20,width:200,height:200};}
        setPointerCapture(id){this.capture=id;}
        hasPointerCapture(id){return this.capture===id;}
        releasePointerCapture(id){assert.equal(this.capture,id);this.capture=null;}
        dispatch(type,opts){
            let prevented=false;
            this.events.get(type)?.({pointerId:1,pointerType:'mouse',button:0,isPrimary:true,clientX:20,clientY:30,...opts,preventDefault(){prevented=true;}});
            return prevented;
        }
    }
    const sandbox={document:{createElement:tag=>new Element(tag)},window:{addEventListener(type,fn){globals.push({type,fn});}}};
    const mount=runInNewContext(helpers+'\n'+source+'\nmakeWriteCanvas',sandbox);
    return {globals,mount(glyph='क'){
        const root=new Element('div');
        mount(root,400,glyph);
        return {root,canvas:root.find(c=>c.tagName==='canvas'),button:text=>root.find(c=>c.tagName==='button'&&c.innerHTML===text)};
    }};
}
test('repeated handwriting mounts attach local pointer handlers and no retained window listener',()=>{
    const f=fixture();
    const canvases=[];
    for(let i=0;i<3;i++)canvases.push(f.mount().canvas);
    assert.equal(f.globals.length,0,'repeated mounts must not retain window listeners');
    for(const canvas of canvases){
        assert.match(canvas.id,/^writepad-/);
        for(const name of ['pointerdown','pointermove','pointerup','pointercancel','lostpointercapture'])assert.ok(canvas.events.has(name));
    }
    assert.match(css,/\.writewrap canvas\s*\{[^}]*touch-action:\s*none/);
});
test('mouse/touch/pen pointer capture and cancellation preserve scaled drawing and ignore unrelated input',()=>{
    const f=fixture(),{canvas,root}=f.mount();
    assert.equal(canvas.dispatch('pointerdown',{pointerId:1}),true);
    assert.equal(canvas.capture,1);
    assert.equal(canvas.dispatch('pointermove',{pointerId:1,clientX:40,clientY:50}),true);
    assert.deepEqual(canvas.strokes,[{path:[[20,20],[60,60]],width:3}]);
    assert.equal(canvas.dispatch('pointermove',{pointerId:2}),false);
    assert.equal(canvas.strokes.length,1);
    canvas.dispatch('pointerup',{pointerId:1,clientX:300,clientY:300});
    assert.equal(canvas.capture,null);
    canvas.dispatch('pointermove',{pointerId:1});assert.equal(canvas.strokes.length,1);
    assert.equal(canvas.dispatch('pointerdown',{pointerId:2,pointerType:'touch'}),true);
    assert.equal(canvas.dispatch('pointerdown',{pointerId:3,pointerType:'touch',isPrimary:false}),false);
    assert.equal(canvas.capture,2);
    canvas.dispatch('pointermove',{pointerId:2,pointerType:'touch',clientX:30,clientY:40});
    assert.equal(canvas.strokes.length,2);
    canvas.dispatch('pointercancel',{pointerId:2,pointerType:'touch'});
    assert.equal(canvas.capture,null);
    canvas.dispatch('pointermove',{pointerId:2});assert.equal(canvas.strokes.length,2);
    const slider=root.find(c=>c.tagName==='input'&&c.type==='range');
    slider.value=7; slider.oninput();
    canvas.dispatch('pointerdown',{pointerId:4,pointerType:'pen'});
    canvas.dispatch('pointermove',{pointerId:4,pointerType:'pen',clientX:40,clientY:50});
    assert.equal(canvas.strokes.length,3);
    assert.equal(canvas.strokes.at(-1).width,7);
    canvas.capture=null; // native capture already lost
    canvas.dispatch('lostpointercapture',{pointerId:4});
    canvas.dispatch('pointermove',{pointerId:4});assert.equal(canvas.strokes.length,3);
    assert.equal(canvas.dispatch('pointerdown',{pointerId:5,button:2}),false);
    assert.equal(canvas.dispatch('pointerdown',{pointerId:6,pointerType:'touch',isPrimary:false}),false);
    assert.equal(canvas.capture,null);
});
test('existing handwriting glyph, ghost and clear controls still redraw the grid',()=>{
    const f=fixture(),{canvas,button}=f.mount('क');
    assert.equal(canvas.glyphs.at(-1),'क');
    button('ख').onclick();
    assert.equal(canvas.glyphs.at(-1),'ख');
    const before=canvas.glyphs.length,clears=canvas.clearCount;
    button('Образец: вкл').onclick();
    assert.equal(canvas.glyphs.length,before);
    assert.equal(canvas.clearCount,clears+1);
    button('Очистить').onclick();
    assert.equal(canvas.clearCount,clears+2);
});

test('redrawing during an active stroke releases pointer capture and ignores the old move', () => {
    for (const action of ['ख', 'Образец: вкл', 'Очистить']) {
        const { canvas, button } = fixture().mount('क');
        canvas.dispatch('pointerdown', { pointerId: 1 });
        canvas.dispatch('pointermove', { pointerId: 1, clientX: 40, clientY: 50 });
        assert.equal(canvas.strokes.length, 1);
        assert.equal(canvas.capture, 1);

        button(action).onclick();
        assert.equal(canvas.capture, null, action);
        assert.equal(canvas.dispatch('pointermove', { pointerId: 1, clientX: 50, clientY: 60 }), false);
        assert.equal(canvas.strokes.length, 1);

        assert.equal(canvas.dispatch('pointerdown', { pointerId: 2 }), true);
        canvas.dispatch('pointermove', { pointerId: 2, clientX: 30, clientY: 40 });
        assert.equal(canvas.strokes.length, 2);
        canvas.dispatch('pointerup', { pointerId: 2 });
        assert.equal(canvas.capture, null);
    }
});
