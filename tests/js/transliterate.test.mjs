import assert from 'node:assert/strict';
import test from 'node:test';

test('the playground converts IAST names regardless of case without rewriting the IAST panel', async () => {
    const inputEvents = new Map();
    const nodes = {
        'hub-transliterate-input': {
            value: '',
            addEventListener: (event, callback) => inputEvents.set(event, callback),
        },
        'hub-result-deva': {},
        'hub-result-iast': {},
        'hub-result-slp1': {},
    };
    globalThis.document = {
        getElementById: (id) => nodes[id] ?? null,
        addEventListener: (event, callback) => {
            assert.equal(event, 'DOMContentLoaded');
            callback();
        },
    };

    try {
        await import('../../resources/js/transliterate.js');

        for (const [iast, slp1, devanagari] of [
            ['Rāma', 'rAma', 'राम'],
            ['Śiva', 'Siva', 'शिव'],
            ['Maria', 'maria', 'मरिअ'],
            ['kṛṣṇa', 'kfzRa', 'कृष्ण'],
            ['oṃ', 'oM', 'ओं'],
            ['ā', 'A', 'आ'],
            ['kḹ', 'kX', 'कॣ'],
        ]) {
            for (const input of [iast, iast.normalize('NFD')]) {
                nodes['hub-transliterate-input'].value = input;
                inputEvents.get('input')();
                assert.equal(nodes['hub-result-iast'].textContent, input);
                assert.equal(nodes['hub-result-slp1'].textContent, slp1, input);
                assert.equal(nodes['hub-result-deva'].textContent, devanagari, input);
            }
        }
    } finally {
        delete globalThis.document;
    }
});


test('dependent vocalic LL round trips for each supported consonant', async () => {
    const { slp1_to_devanagari, deva_to_slp1, deva_to_iast } = await import('../../resources/js/vendor/sanskrit-util.js');
    for (const consonant of 'kKgGNcCjJYwWqQRtTdDnpPbBmyrlvSzshL') {
        const input = consonant + 'X';
        const expected = slp1_to_devanagari(consonant + 'a') + 'ॣ';
        assert.equal(slp1_to_devanagari(input), expected);
        assert.equal(deva_to_slp1(expected), input);
        assert.ok(deva_to_iast(expected).endsWith('ḹ'));
    }
    assert.equal(slp1_to_devanagari('X'), 'ॡ');
    assert.equal(slp1_to_devanagari('kx'), 'कॢ');
});
