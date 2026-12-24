import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const source = readFileSync(new URL('../../resources/views/student/partials/homework.blade.php', import.meta.url), 'utf8');

test('homework native attachment picker remains keyboard-focusable with visible label focus', () => {
    const labels = [...source.matchAll(/<label\s+([^>]+)>([\s\S]*?)<\/label>/g)];
    const matches = labels.filter(m => /<input\s+type="file"\s+name="files\[\]"/.test(m[2]));
    assert.equal(matches.length, 1, 'Expected exactly one native attachment label');
    const [, labelAttrs, contents] = matches[0];
    const input = contents.match(/<input\s+type="file"[^>]+>/)?.[0];
    assert.ok(input);
    const inputClasses = input.match(/class="([^"]+)"/)?.[1].split(/\s+/) || [];
    const labelClasses = labelAttrs.match(/class="([^"]+)"/)?.[1].split(/\s+/) || [];
    assert.ok(inputClasses.includes('sr-only'), 'Visually hidden native picker must be focusable');
    assert.ok(!inputClasses.includes('hidden'), 'display:none removes native picker from keyboard navigation');
    assert.ok(!/\b(?:disabled|hidden|inert)\b(?![-\w])/u.test(input.replace(/class="[^"]+"/, '')));
    assert.ok(!/tabindex="-1"/i.test(input));
    assert.ok(labelClasses.includes('focus-within:ring-2'));
    assert.ok(labelClasses.includes('focus-within:ring-brand'));
    assert.match(input, /\bmultiple\b/);
    assert.ok(input.includes('accept="{{ $hwAccept }}"'));
    assert.ok(input.includes('x-ref="picker"'));
    assert.ok(input.includes('x-on:change="add($event.target)"'));
    assert.match(contents, /Прикрепить файлы/);
});
