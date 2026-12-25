import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const markup = readFileSync(new URL('../../public/lila/index.html', import.meta.url), 'utf8');

test('Lila catalog describes the free rounds per series in both locales', () => {
    const notice = markup.match(/<p class="free" data-en="([^"]+)">([^<]+)<\/p>/);
    assert.ok(notice, 'missing the bilingual free-round notice');
    assert.match(notice[1], /^🎉 Play five rounds in each series for free without signing up\. /u);
    assert.match(notice[2], /^🎉 Пять раундов в каждой серии можно пройти бесплатно и без регистрации\. /u);
    assert.ok(notice[1].endsWith('If you like them, create a free student account to keep practicing.'));
    assert.ok(notice[2].endsWith('Понравится — заведите бесплатный кабинет ученика и занимайтесь дальше.'));
});
