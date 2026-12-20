import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const html = readFileSync(new URL('../fixtures/transliterate-copy-demo.html', import.meta.url), 'utf8');

test('copy demo writes exactly the selected output to its local stub', () => {
  const outputs = new Map(Array.from(
    html.matchAll(/<output id="([^"]+)"[^>]*>([^<]*)<\/output>/g),
    ([, id, textContent]) => [id, { textContent }],
  ));
  const buttons = new Map(Array.from(
    html.matchAll(/<button type="button" data-copy-result="([^"]+)">([^<]+)<\/button>/g),
    ([, copyResult, label]) => {
      const button = new EventTarget();
      button.dataset = { copyResult };
      return [label, button];
    },
  ));
  assert.equal(buttons.size, 2);
  const document = {
    getElementById: (id) => outputs.get(id),
    querySelectorAll: (selector) => {
      assert.equal(selector, '[data-copy-result]');
      return [...buttons.values()];
    },
  };

  // Throw even on reading navigator.clipboard, let alone writing to it.
  const navigator = {
    get clipboard() {
      assert.fail('prototype accessed the system clipboard');
    },
  };
  runInNewContext(html.match(/<script>([\s\S]+)<\/script>/)[1], { document, navigator });

  const preview = outputs.get('clipboard-preview');
  assert.equal(preview.textContent, '');
  for (const [label, expected] of [
    ['Копировать деванагари', 'राम'],
    ['Копировать SLP1', 'rAma'],
    ['Копировать деванагари', 'राम'],
  ]) {
    const button = buttons.get(label);
    assert.ok(button, label);
    button.dispatchEvent(new Event('click'));
    assert.equal(preview.textContent, expected);
  }
});
