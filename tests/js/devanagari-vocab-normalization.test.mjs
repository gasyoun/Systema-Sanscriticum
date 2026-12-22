import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const app = readFileSync(new URL('../../public/interactive/devanagari-de7107/app.js', import.meta.url), 'utf8');
const data = readFileSync(new URL('../../public/interactive/devanagari-de7107/data.js', import.meta.url), 'utf8');
const VOCAB = new Function(data + '; return VOCAB;')();
const start = app.indexOf("  else if (id === 'vocab')");
const end = app.indexOf("  else if (id === 'writing')", start);
assert.ok(start >= 0 && end > start);
const source = app.slice(start, end).replace("  else if (id === 'vocab')", '  if (true)');

class Element {
    constructor(tag, cls, html) {
        this.tagName = tag;
        this.className = cls;
        this.html = html || '';
        this.children = [];
        this.style = {};
    }

    appendChild(child) { this.children.push(child); }
    set innerHTML(value) { this.html = value; this.children = []; }
    get innerHTML() { return this.html; }
}

function fixture() {
    const main = new Element('main');
    const el = (...args) => new Element(...args);
    const esc = (value) => String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    new Function('main', 'el', 'VOCAB', 'esc', 'speakAvailable', source)(
        main, el, VOCAB, esc, () => false,
    );
    const input = main.children.find((node) => node.tagName === 'input');
    const table = main.children.find((node) => node.tagName === 'table');
    return (query) => {
        input.value = query;
        input.oninput();
        return table.children.slice(1).map((row) => row.innerHTML);
    };
}

test('the vocabulary filter treats NFC and NFD IAST as identical across the actual corpus', () => {
    const query = fixture();
    const rows = query('');
    assert.equal(VOCAB.length, 95);
    assert.equal(rows.length, 95);
    assert.equal(VOCAB.filter((word) => word.iast !== word.iast.normalize('NFD')).length, 58);

    for (const word of VOCAB) {
        const nfc = word.iast.normalize('NFC');
        const nfd = word.iast.normalize('NFD');
        const needle = nfc.toLowerCase();
        // Existing NFC behavior is unchanged: same matching rows and ordering.
        const expected = rows.filter((_row, index) => {
            const item = VOCAB[index];
            return item.iast.toLowerCase().includes(needle)
                || item.ru.toLowerCase().includes(needle)
                || item.dev.includes(needle);
        });
        assert.ok(expected.length > 0, word.iast);
        assert.deepEqual(query(nfc), expected, 'NFC: ' + word.iast);
        assert.deepEqual(query(nfd), expected, 'NFD: ' + word.iast);
        assert.deepEqual(query(nfd.toUpperCase()), expected, 'uppercase NFD: ' + word.iast);
    }
    assert.equal(query('kṛṣṇa').length, 1);
    assert.equal(query('kṛṣṇa'.normalize('NFD')).length, 1);
});

test('the actual vocabulary still searches Devanagari, Russian and empty input', () => {
    const query = fixture();
    const rows = query('');
    for (const word of VOCAB) {
        for (const input of [word.dev, word.ru]) {
            const needle = input.trim().toLowerCase();
            const expected = rows.filter((_row, index) => {
                const item = VOCAB[index];
                return item.iast.toLowerCase().includes(needle)
                    || item.ru.toLowerCase().includes(needle)
                    || item.dev.includes(needle);
            });
            assert.deepEqual(query(input), expected, input);
            assert.deepEqual(query(input.normalize('NFD')), expected, 'NFD: ' + input);
        }
    }
    assert.deepEqual(query(''), rows);
});
