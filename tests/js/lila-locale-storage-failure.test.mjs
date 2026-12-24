import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const script = readFileSync(new URL('../../public/lila/locale.js', import.meta.url), 'utf8');

function fixture(initial, behavior = 'normal') {
    let value = initial;
    let reloads = 0;
    let writes = 0;
    const window = {};
    const mount = {
        children: [],
        appendChild(node) { this.children.push(node); },
        set innerHTML(_) { this.children = []; },
    };
    const storage = {
        getItem(key) {
            assert.equal(key, 'sgx_locale_v1');
            if (behavior === 'blocked-all') throw new Error('Storage unavailable');
            return value;
        },
        setItem(key, next) {
            assert.equal(key, 'sgx_locale_v1');
            writes++;
            if (behavior === 'blocked' || behavior === 'blocked-all') throw new Error('Storage unavailable');
            if (behavior !== 'no-op') value = next;
        },
    };
    runInNewContext(script, {
        window, localStorage: storage,
        location: { reload() { reloads++; } },
        document: {
            createElement(tag) {
                return {
                    tag, attributes: {},
                    setAttribute(name, val) { this.attributes[name] = val; },
                    addEventListener(type, fn) { assert.equal(type, 'click'); this.click = fn; },
                };
            },
        },
    });
    window.SgxLocale.renderToggle(mount);
    return {
        api: window.SgxLocale,
        button: (loc) => mount.children.find((node) => node.tag === 'button' && node.textContent === loc.toUpperCase()),
        status: () => mount.children.find((node) => node.attributes.role === 'status'),
        snapshot: () => ({ value, writes, reloads }),
    };
}

for (const initial of ['ru', 'en']) {
    const target = initial === 'ru' ? 'en' : 'ru';
    test(initial + ': successful language change saves once and reloads once', () => {
        const f = fixture(initial);
        f.button(initial).click();
        assert.deepEqual(f.snapshot(), { value: initial, writes: 0, reloads: 0 });
        f.button(target).click();
        assert.deepEqual(f.snapshot(), { value: target, writes: 1, reloads: 1 });
        assert.equal(f.api.get(), target);
    });

    test(initial + ': blocked/no-op storage does not reload or reset current round', () => {
        for (const behavior of ['blocked', 'no-op']) {
            const f = fixture(initial, behavior);
            assert.equal(f.status()?.hidden ?? true, true);
            f.button(target).click();
            assert.deepEqual(f.snapshot(), { value: initial, writes: 1, reloads: 0 });
            assert.equal(f.api.get(), initial);
            assert.equal(f.button(initial).attributes['aria-pressed'], 'true');
            assert.equal(f.button(target).attributes['aria-pressed'], 'false');
            assert.equal(f.status().hidden, false);
            assert.match(f.status().textContent, initial === 'en' ? /Could not save/ : /Не удалось сохранить/);
        }
    });
}

test('storage read and write denied falls back to Russian without reload', () => {
    const f = fixture('en', 'blocked-all');
    assert.equal(f.api.get(), 'ru');
    assert.equal(f.api.pick({ ru: { task: 'Задание' }, en: { task: 'Task' } }, 'task'), 'Задание');
    f.button('en').click();
    assert.equal(f.snapshot().reloads, 0);
    assert.equal(f.status().hidden, false);
    assert.match(f.status().textContent, /Не удалось сохранить/);
});

test('partial locale falls back when key or branch absent', () => {
    const f = fixture('en');
    assert.equal(f.api.pick({ ru: { task: 'Синтетика', feedback: 'Ок' }, en: { feedback: 'OK' } }, 'task'), 'Синтетика');
    assert.equal(f.api.pick({ ru: { task: 'Синтетика' } }, 'task'), 'Синтетика');
    assert.equal(f.api.pick({ ru: { task: 'Синтетика' }, en: { task: 'Synthetic' } }, 'task'), 'Synthetic');
    assert.equal(f.api.pick({ ru: {}, en: {} }, 'task'), '');
    assert.equal(f.api.pick(null, 'task'), '');
});
