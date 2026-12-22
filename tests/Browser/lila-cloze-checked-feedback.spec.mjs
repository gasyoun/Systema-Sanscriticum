import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const url = 'http://lila.test/lila/cloze/verb-fill/';
const publicRoot = new URL('../../public/', import.meta.url);
const assets = new Map([
    ['/lila/cloze/verb-fill/', ['lila/cloze/verb-fill/index.html', 'text/html']],
    ['/lila/cloze/engine.js', ['lila/cloze/engine.js', 'text/javascript']],
    ['/lila/cloze/engine.css', ['lila/cloze/engine.css', 'text/css']],
]);
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });

try {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    await context.route('**/*', async route => {
        const { origin, pathname } = new URL(route.request().url());
        const asset = assets.get(pathname);
        if (origin !== 'http://lila.test' || !asset) {
            await route.abort();
            return;
        }
        await route.fulfill({ contentType: asset[1] + '; charset=utf-8', body: await readFile(new URL(asset[0], publicRoot)) });
    });
    const page = await context.newPage();
    await page.goto(url);
    const cdp = await context.newCDPSession(page);
    const [first, second] = await page.getByRole('combobox').all();
    const check = page.getByRole('button', { name: 'Проверить', exact: true });
    const reset = page.getByRole('button', { name: 'Заново', exact: true });
    const status = page.getByRole('status');
    const focused = locator => locator.evaluate(el => el === document.activeElement);

    async function choose(select, value) {
        assert.equal(await focused(select), true);
        const { current, target } = await select.evaluate((el, desired) => ({
            current: el.selectedIndex,
            target: Array.from(el.options).findIndex(opt => opt.value === desired),
        }), value);
        assert.ok(target > 0);
        const arrow = target > current ? 'ArrowDown' : 'ArrowUp';
        for (let i = 0; i < Math.abs(target - current); i++) await page.keyboard.press(arrow);
        assert.equal(await select.inputValue(), value);
    }

    async function descriptions() {
        const { root } = await cdp.send('DOM.getDocument');
        const result = [];
        for (let n = 1; n <= 3; n++) {
            const { nodeId } = await cdp.send('DOM.querySelector', {
                nodeId: root.nodeId,
                selector: '.passage > span.blank:nth-of-type(' + n + ') select',
            });
            assert.ok(nodeId);
            const { nodes: [node] } = await cdp.send('Accessibility.getPartialAXTree', { nodeId, fetchRelatives: false });
            assert.equal(node.role?.value, 'combobox');
            result.push(node.description?.value ?? '');
        }
        return result;
    }

    async function pressCheck(key) {
        for (let i = 0; i < 3; i++) await page.keyboard.press('Shift+Tab');
        assert.equal(await focused(check), true);
        await page.keyboard.press(key);
        assert.equal(await focused(check), true);
        assert.equal(await status.count(), 1);
        assert.equal(await status.textContent(), 'Верно 1 из 11.');
    }

    async function names() {
        const { root } = await cdp.send('DOM.getDocument');
        const { nodeIds } = await cdp.send('DOM.querySelectorAll', {
            nodeId: root.nodeId, selector: 'select.cloze-select',
        });
        return Promise.all(nodeIds.map(async nodeId => {
            const { nodes: [node] } = await cdp.send('Accessibility.getPartialAXTree', { nodeId, fetchRelatives: false });
            return node.name?.value;
        }));
    }

    const baseNames = Array.from({ length: 11 }, (_, i) => 'Пропуск ' + (i + 1));
    const glosses = ['идет', 'дрожит', 'вянет', 'цветет', 'стоит', 'говорит', 'плодоносит', 'распускается', 'читает', 'падает', 'сияет'];
    const hintNames = baseNames.map((name, i) => name + ' — ' + glosses[i]);
    assert.deepEqual(await names(), baseNames);
    await page.getByRole('button', { name: 'Показать подсказки' }).press('Enter');
    assert.deepEqual(await names(), hintNames);
    await reset.press('Enter');
    assert.deepEqual(await names(), hintNames);
    await page.getByRole('button', { name: 'Скрыть подсказки' }).press('Enter');
    assert.deepEqual(await names(), baseNames);

    assert.deepEqual(await descriptions(), ['', '', '']);
    await check.focus();
    await page.keyboard.press('Tab');
    assert.equal(await focused(reset), true);
    await page.keyboard.press('Tab');
    await choose(first, 'तिष्ठति');
    await page.keyboard.press('Tab');
    await choose(second, 'स्फुरति');
    await pressCheck('Enter');
    assert.deepEqual(await descriptions(), ['Ответ неверный.', 'Ответ верный.', '']);
    await page.getByRole('button', { name: 'Показать подсказки' }).press('Enter');
    assert.deepEqual(await names(), hintNames);
    assert.deepEqual(await descriptions(), ['Ответ неверный.', 'Ответ верный.', '']);
    await page.getByRole('button', { name: 'Скрыть подсказки' }).press('Enter');
    assert.deepEqual(await names(), baseNames);
    assert.deepEqual(await descriptions(), ['Ответ неверный.', 'Ответ верный.', '']);
    await check.focus();

    await page.keyboard.press('Tab');
    await page.keyboard.press('Tab');
    await choose(first, 'गच्छति');
    assert.equal(await status.textContent(), '');
    assert.deepEqual(await descriptions(), ['', '', '']);
    await page.keyboard.press('Tab');
    await choose(second, 'वदति');
    await pressCheck('Space');
    assert.deepEqual(await descriptions(), ['Ответ верный.', 'Ответ неверный.', '']);

    await page.keyboard.press('Tab');
    assert.equal(await focused(reset), true);
    await page.keyboard.press('Enter');
    assert.equal(await focused(reset), true);
    assert.equal(await first.inputValue(), '');
    assert.equal(await second.inputValue(), '');
    assert.equal(await status.textContent(), '');
    assert.deepEqual(await descriptions(), ['', '', '']);
    assert.deepEqual(await names(), baseNames);
    console.log('Cloze keyboard check, accessible hints, per-field feedback, edit and reset passed.');
} finally {
    await browser.close();
}
