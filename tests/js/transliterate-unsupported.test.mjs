import assert from 'node:assert/strict';
import test from 'node:test';

test('IAST playground rejects only unsupported letters that would become SLP1 aliases', async () => {
    const inputEvents = new Map(), attrs = new Map([['aria-describedby','fixture-help']]);
    const nodes = {
        'hub-transliterate-input': {
            value: '',
            addEventListener: (event, callback) => inputEvents.set(event, callback),
            getAttribute: name=>attrs.get(name)??null,
            setAttribute: (name,val)=>attrs.set(name,val),
            removeAttribute: name=>attrs.delete(name),
            insertAdjacentElement(position,node) { assert.equal(position,'afterend'); nodes[node.id]=node; },
        },
        'hub-result-deva': {},
        'hub-result-iast': {},
        'hub-result-slp1': {},
    };
    globalThis.document = {
        getElementById: id=>nodes[id]??null,
        addEventListener(event, callback) { assert.equal(event,'DOMContentLoaded'); callback(); },
        createElement(tag) {
            assert.equal(tag,'p');
            const attrs=new Map();
            return { setAttribute:(name,val)=>attrs.set(name,val), getAttribute:name=>attrs.get(name)??null };
        },
    };
    const update=input=>{
        nodes['hub-transliterate-input'].value=input;
        inputEvents.get('input')();
        assert.equal(nodes['hub-result-iast'].textContent,input||'—');
    };
    try {
        await import('../../resources/js/transliterate.js');
        for(const [input, letters] of [['Alex','x'],['Fedor','f'],['q,w,z','q, w, z'],['Xx','x']]){
            update(input);
            assert.equal(nodes['hub-result-slp1'].textContent,'—');
            assert.equal(nodes['hub-result-deva'].textContent,'—');
            const error=nodes['hub-transliterate-error'];
            assert.equal(error.hidden,false);
            assert.equal(error.getAttribute('role'),'alert');
            assert.match(error.textContent,new RegExp(letters));
            assert.equal(attrs.get('aria-invalid'),'true');
            assert.equal(attrs.get('aria-describedby'),'fixture-help hub-transliterate-error');
        }
        for(const [input,slp1,deva] of [
            ['ṛ ḍ ṭ ḷ ṣ','f q w x z','ऋ ड् ट् ऌ ष्'],
            ['Maria','maria','मरिअ'],
            ['rāma, śiva!','rAma, Siva!','राम, शिव!'],
            ['so’ham',"so'ham",'सोऽहम्'],
            ['привет','привет','привет'],
            ['','—','—'],
        ]){
            for(const text of [input,input.normalize('NFD')]){
                update(text);
                assert.equal(nodes['hub-result-slp1'].textContent,slp1);
                assert.equal(nodes['hub-result-deva'].textContent,deva);
                assert.equal(nodes['hub-transliterate-error'].hidden,true);
                assert.equal(nodes['hub-transliterate-error'].textContent,'');
                assert.equal(attrs.has('aria-invalid'),false);
                assert.equal(attrs.get('aria-describedby'),'fixture-help');
            }
        }
    } finally { delete globalThis.document; }
});
