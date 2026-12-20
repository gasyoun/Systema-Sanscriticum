import assert from 'node:assert/strict';
import test from 'node:test';

test('playground converts canonically equivalent IAST without rewriting input', async (t) => {
  const events = new EventTarget();
  const input = new EventTarget();
  input.value = 'rāma';
  const iast = {};
  const slp1 = {};
  const deva = {};
  const elements = {
    'hub-transliterate-input': input,
    'hub-result-iast': iast,
    'hub-result-slp1': slp1,
    'hub-result-deva': deva,
  };

  events.getElementById = (id) => elements[id];
  const previousDocument = globalThis.document;
  globalThis.document = events;
  t.after(() => {
    if (previousDocument === undefined) delete globalThis.document;
    else globalThis.document = previousDocument;
  });

  await import('../../resources/js/transliterate.js');
  events.dispatchEvent(new Event('DOMContentLoaded'));
  assert.deepEqual([slp1.textContent, deva.textContent], ['rAma', 'राम']);

  for (const [value, expectedSlp1, expectedDeva] of [
    ['rāma', 'rAma', 'राम'],
    ['ra\u0304ma', 'rAma', 'राम'],
    ['rama', 'rama', 'रम'],
    ['kṛta', 'kfta', 'कृत'],
    ['kr\u0323ta', 'kfta', 'कृत'],
    ['krta', 'krta', 'क्र्त'],
    ['', '—', '—'],
  ]) {
    input.value = value;
    input.dispatchEvent(new Event('input'));
    assert.deepEqual([slp1.textContent, deva.textContent], [expectedSlp1, expectedDeva], JSON.stringify(value));
    assert.equal(input.value, value);
    assert.equal(iast.textContent, value || '—');
  }
});
