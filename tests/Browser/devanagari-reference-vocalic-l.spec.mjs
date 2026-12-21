// node --test tests/Browser/devanagari-reference-vocalic-l.spec.mjs
// Desktop static reference and print styles, without LMS, forms, or network.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { chromium } from 'playwright';

const url = 'https://course.test/interactive/devanagari-de7107/';
const types = {
    'index.html': 'text/html',
    'course.css': 'text/css',
    'scorm.js': 'application/javascript',
    'data.js': 'application/javascript',
    'app.js': 'application/javascript',
};
const assets = Object.fromEntries(Object.keys(types).map(name => [
    name,
    readFileSync(new URL(`../../public/interactive/devanagari-de7107/${name}`, import.meta.url), 'utf8'),
]));

async function withReference(section, heading, exercise) {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH || undefined });
    try {
        const context = await browser.newContext({
            viewport: { width: 1280, height: 900 },
            serviceWorkers: 'block',
        });
        await context.route('**/*', route => {
            const request = route.request();
            if (request.method() !== 'GET' || !request.url().startsWith(url)) return route.abort();
            const file = request.url().slice(url.length) || 'index.html';
            return Object.hasOwn(assets, file)
                ? route.fulfill({ contentType: `${types[file]}; charset=utf-8`, body: assets[file] })
                : route.abort();
        });

        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.goto(url + '#/ref/' + section);
        await page.getByRole('heading', { name: heading, exact: true }).waitFor();
        await exercise(page);
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
}

async function openCard(page, iast) {
    await page.locator('#main .lcard').filter({ has: page.getByText(iast, { exact: true }) }).click();
    const card = page.locator('#modal-root .letter-modal');
    await card.waitFor();
    assert.equal(await card.locator('.ia-big').innerText(), iast);
    return card;
}

test('the short vocalic l card spells the example with the vocalic l sign', async () => {
    await withReference('alphabet', 'Алфавит целиком', async page => {
        const card = await openCard(page, 'ḷ');
        assert.equal(await card.locator('dt:text-is("Матра") + dd .dev-inline').innerText(), 'कॢ');
        const example = card.locator('dt:text-is("Пример") + dd');
        assert.equal(await example.locator('.dev-inline').innerText(), 'कॢप्');
        assert.equal(await example.locator('b').innerText(), 'kḷp');
    });
});

test('the long vocalic l card does not use a short vocalic l example', async () => {
    await withReference('alphabet', 'Алфавит целиком', async page => {
        const card = await openCard(page, 'ḹ');
        assert.equal(await card.locator('dt:text-is("Матра") + dd .dev-inline').innerText(), 'कॣ');
        assert.equal(await card.locator('dt:text-is("Пример") + dd').count(), 0);
    });
});

test('the print reference still shows both vocalic l signs and all 25 consonants', async () => {
    await withReference('print', 'Прописи для печати', async page => {
        await page.emulateMedia({ media: 'print' });
        const square = page.locator('h3:text-is("Квадрат 5×5 (спарша)") + .printgrid');
        const vowels = page.locator('h3:text-is("Гласные и матры") + .printgrid');
        assert.equal(await square.locator('.printcell').count(), 25);
        assert.equal(await vowels.evaluate(el => getComputedStyle(el).display), 'grid');
        const glyphs = await vowels.locator('.printcell').allTextContents();
        assert.ok(glyphs.includes('कॢ'));
        assert.ok(glyphs.includes('कॣ'));
        assert.equal(await page.locator('.noprint').isVisible(), false);
    });
});
