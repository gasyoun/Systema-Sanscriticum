import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const engine = readFileSync(new URL('../../public/lila/table/engine.js', import.meta.url), 'utf8');
const page = readFileSync(new URL('../../public/lila/table/verb-conjugation-grid/index.html', import.meta.url), 'utf8');

class Element {
  attributes = new Map();
  classList = { add() {}, remove() {} };
  children = [];
  constructor(tagName) { this.tagName = tagName; }
  appendChild(child) { this.children.push(child); }
  setAttribute(name, value) { this.attributes.set(name, value); }
  addEventListener() {}
}

function fixture() {
  const app = new Element('main');
  const context = {
    document: { createElement: (tag) => new Element(tag), getElementById: () => app },
    setInterval: () => 1,
    window: {},
  };
  runInNewContext(engine, context);
  context.TableExercise = context.window.TableExercise;
  return { app, context };
}

test('the conjugation exercise exposes person and number through row headings', () => {
  const { app, context } = fixture();
  // Mount the production config, but not the external gate or telemetry.
  runInNewContext(page.match(/<script>\s*(TableExercise\.mount[\s\S]+?)<\/script>/)[1], context);
  const table = app.children.find((el) => el.className === 'board-wrap').children[0];
  const rows = table.children;
  assert.equal(rows.length, 6);
  assert.deepEqual(rows[0].children.slice(1).map((el) => el.attributes.get('scope')), ['col', 'col', 'col', 'col']);
  for (const [r, c, expected] of [
    [1, 1, '1-е лицо, единственное число'],
    [1, 4, '1-е лицо, единственное число'],
    [2, 2, '2-е лицо, единственное число'],
    [3, 3, '3-е лицо, единственное число'],
    [4, 4, '3-е лицо, двойственное число'],
    [5, 1, '3-е лицо, множественное число'],
  ]) {
    const [header] = rows[r].children;
    assert.equal(header.tagName, 'th');
    assert.equal(header.attributes.get('scope'), 'row');
    assert.equal(header.children[0].textContent, expected);
    assert.equal(rows[r].children[c].tagName, 'td');
    assert.equal(rows[r].children[c].attributes.has('aria-label'), false);
  }
  assert.equal(rows.slice(1).flatMap((row) => row.children).filter((el) => el.className === 'empty fillable').length, 20);
});

test('tables that do not opt in keep the existing cell labels', () => {
  const { app, context } = fixture();
  context.TableExercise.mount(app, { cells: [['', 'column'], ['row', 'answer']], shuffle: false });
  const table = app.children.find((el) => el.className === 'board-wrap').children[0];
  assert.equal(table.children[1].children[1].attributes.get('aria-label'), 'Ячейка 2,2');
});
