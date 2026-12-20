import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

test('playground preserves the three short/long vowel contrasts', async (t) => {
  const key = readFileSync(new URL('../../docs/testing/TRANSLITERATE_VOWEL_LENGTH.md', import.meta.url), 'utf8');
  const rows = key.split('\n').filter((line) => /^\| [aiu] \/ /u.test(line));
  assert.equal(rows.length, 3, 'all three vowel contrasts must be present');
  assert.deepEqual(rows.map((line) => line[2]), ['a', 'i', 'u']);
  const document = new EventTarget();
  const input = new EventTarget();
  input.value = '';
  const deva = {};
  const slp1 = {};
  const elements = {
    'hub-transliterate-input': input,
    'hub-result-slp1': slp1,
    'hub-result-deva': deva,
  };
  document.getElementById = (id) => elements[id];
  const previousDocument = globalThis.document;
  globalThis.document = document;
  t.after(() => {
    if (previousDocument === undefined) delete globalThis.document;
    else globalThis.document = previousDocument;
  });

  await import('../../resources/js/transliterate.js');
  document.dispatchEvent(new Event('DOMContentLoaded'));

  for (const row of rows) {
    const columns = row.trim().split('|').slice(1, -1).map((cell) => cell.trim().split(' / '));
    assert.equal(columns.length, 6);
    const [vowels, expectedDeva, expectedSlp1, syllables, syllableDeva, syllableSlp1] = columns;
    for (const [forms, devaKey, slp1Key] of [
      [vowels, expectedDeva, expectedSlp1],
      [syllables, syllableDeva, syllableSlp1],
    ]) {
      assert.equal(forms.length, 2);
      assert.notEqual(devaKey[0], devaKey[1], 'distinct Devanagari contrast expected');
      assert.notEqual(slp1Key[0], slp1Key[1], 'distinct SLP1 contrast expected');
      for (const [i, form] of forms.entries()) {
        input.value = form;
        input.dispatchEvent(new Event('input'));
        assert.deepEqual([deva.textContent, slp1.textContent], [devaKey[i], slp1Key[i]], form);
      }
    }
  }
});
