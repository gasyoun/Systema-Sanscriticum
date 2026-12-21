import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const levels = ['top-25/', 'ru-faces/', 'top-50/', 'top-100/'];
const publishedSource = 'https://github.com/gasyoun/WhitneyRoots';
const sourceFiles = ['', 'top-25/', 'top-50/', 'top-100/'];
const markup = path => readFileSync(new URL('../../public/lila/roots/' + path + 'index.html', import.meta.url), 'utf8');

test('root catalogue and frequency levels point their WhitneyRoots citations to the published source', () => {
    for (const path of sourceFiles) {
        const links = [...markup(path).matchAll(/<a\b[^>]*href="([^"]*)"[^>]*>WhitneyRoots<\/a>/g)].map(match => match[1]);
        assert.deepEqual(links, Array(path ? 1 : 2).fill(publishedSource), path || 'catalogue');
    }
});

test('all four level routes and the back link remain unchanged', () => {
    const catalogue = markup('');
    assert.deepEqual([...catalogue.matchAll(/<a class="card" href="([^"]+)">/g)].map(match => match[1]), levels);
    assert.match(catalogue, /<a class="back" href="\.\.\/">/);
});
