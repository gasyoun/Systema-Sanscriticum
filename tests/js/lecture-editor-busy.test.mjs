import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
const source=readFileSync(new URL('../../public/lecture-editor.js',import.meta.url),'utf8');

function fixture(rebuild = false, initialText = 'synthetic original') {
  const requests = [], timers = [], nodes = [];
  let reloads = 0, caret = 0;
  function element(tag) {
    const e = { tag, children: [], style: {}, dataset: {}, disabled: false, textContent: '', contentEditable: 'false', className: '', events: {},
      classList: { add(name) { e.className += ' ' + name; } },
      appendChild(child) { e.children.push(child); },
      addEventListener(name, fn) { e.events[name] = fn; },
      click() { if (!e.disabled) return e.events.click?.({ preventDefault(){}, stopPropagation(){} }); },
      edit(value) { if (e.contentEditable === 'true') { e.textContent = value; e.events.input?.(); } },
    };
    nodes.push(e);
    return e;
  }
  const span = element('span'), paragraph = element('p'), turn = element('div');
  span.textContent = initialText;
  turn.dataset = { sectionId: 'fixture', blockIndex: '0' };
  paragraph.dataset = { paraIndex: '0' };
  span.closest = () => paragraph;
  const textNode = {};
  span.contains = node => node === textNode;
  paragraph.querySelector = selector => selector === '.para-text' ? span : null;
  turn.querySelectorAll = selector => selector === '.para-text' ? [span] : selector === 'p[data-para-index]' ? [paragraph] : [];
  function selection() {
    return { rangeCount: 1, getRangeAt() {
      return { startContainer: textNode, startOffset: caret, cloneRange() {
        let end = 0;
        return {
          selectNodeContents(node) { assert.equal(node, span); },
          setEnd(node, offset) { assert.equal(node, textNode); end = offset; },
          toString() { return span.textContent.slice(0, end); },
        };
      } };
    } };
  }
  const save = element('button'), status = element('span'), check = element('input');
  check.checked = rebuild;
  const document = { readyState: 'complete', head: element('head'), body: element('body'),
    createElement(tag) {
      const e = element(tag);
      e.querySelector = selector => ({ '#le-save':save, '#le-status':status, '#le-rebuild':check })[selector];
      return e;
    },
    querySelectorAll(selector) {
      if (selector === '.dialog-turn[data-block-type="speech"]' || selector === '[data-section-id][data-block-index]') return [turn];
      if (selector === '.le-editable' || selector === '.le-op-btn') return nodes.filter(e => e.className.trim().split(/\s+/).includes(selector.slice(1)));
      return [];
    },
  };
  runInNewContext(source, {
    document, window: { __LECTURE_BUILDER__: { patchUrl: '/fixture', draftId:'fixture' }, getSelection: selection },
    console: { info(){}, error(){} }, alert(){}, confirm(){return true;},
    location: { reload(){reloads++;} }, setTimeout(fn){timers.push(fn);},
    fetch(url, opts) {
      assert.equal(url, '/fixture');
      assert.equal(opts.method, 'POST');
      return new Promise(resolve => requests.push({ data: JSON.parse(opts.body), finish(ok=true){ resolve({ ok, json: async () => ({ok, error:'synthetic failure'}) }); } }));
    }
  });
  const op = nodes.find(n=>n.className === 'le-op-btn');
  const split = nodes.find(n=>n.title === 'Разбить абзац по курсору');
  return {span, save, status, check, requests, timers, op, split, caretAt(prefix) { caret = prefix.length; }, reloads:()=>reloads};
}
const tick = () => new Promise(resolve => setImmediate(resolve));
test('save locks all edits and structural controls until synthetic acknowledgement', async () => {
  const f=fixture();
  f.span.edit('synthetic sent');
  const pending=f.save.click();
  assert.equal(f.requests.length,1);
  assert.equal(f.requests[0].data.patches[0].value,'synthetic sent');
  f.span.edit('synthetic unsent');
  assert.equal(f.span.textContent,'synthetic sent');
  assert.equal(f.save.disabled,true);
  assert.equal(f.op.disabled,true);
  assert.equal(f.check.disabled,true);
  f.save.click(); f.op.click();
  assert.equal(f.requests.length,1);
  f.requests[0].finish(); await pending;
  assert.equal(f.span.contentEditable,'true');
  assert.equal(f.op.disabled,false);
  f.span.edit('synthetic later');
  assert.equal(f.save.disabled,false);
});
test('rebuild keeps edits locked until scheduled reload', async () => {
  const f=fixture(true);
  f.span.edit('synthetic sent');
  const pending=f.save.click();
  f.requests[0].finish(); await pending;
  assert.equal(f.timers.length,1);
  assert.equal(f.span.contentEditable,'false');
  assert.equal(f.op.disabled,true);
  f.span.edit('synthetic unsent');
  assert.equal(f.span.textContent,'synthetic sent');
  f.timers[0]();
  assert.equal(f.reloads(),1);
});
test('failed save unlocks controls and retains text for retry',async()=>{
  const f=fixture();
  f.span.edit('synthetic sent');
  const pending=f.save.click(); f.requests[0].finish(false); await pending;
  assert.equal(f.span.contentEditable,'true');
  assert.equal(f.save.disabled,false);
  const retry=f.save.click();
  assert.equal(f.requests[1].data.patches[0].value,'synthetic sent');
  f.requests[1].finish(); await retry;
});
test('structural operations are single flight; failure unlocks', async()=>{
  const f=fixture();
  f.op.click(); f.op.click();
  assert.equal(f.requests.length,1);
  assert.equal(f.span.contentEditable,'false');
  f.requests[0].finish(false); await tick();
  assert.equal(f.span.contentEditable,'true');
  assert.equal(f.op.disabled,false);
});


for (const [prefix, expectedOffset] of [
  ['𑌅𑌆धर्मः ', 8],
  ['🕉 धर्मः ', 8],
  ['धर्मः ', 6],
  ['a\u0304tmā ', 6],
]) {
  test('split sends PHP codepoint offset after ' + JSON.stringify(prefix), async () => {
    const f = fixture(false, prefix + 'योगः');
    f.caretAt(prefix);
    f.split.click();
    assert.equal(f.requests.length, 1);
    assert.deepEqual(f.requests[0].data, {
      patches: [{ section_id: 'fixture', op: 'split_para', block_index: 0, para_index: 0, offset: expectedOffset }],
      rebuild: true,
    });
    f.requests[0].finish(); await tick();
    assert.equal(f.reloads(), 1);
  });
}
