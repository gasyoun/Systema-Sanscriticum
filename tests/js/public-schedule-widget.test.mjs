import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const script = readFileSync(new URL('../../public/widgets/schedule.js', import.meta.url), 'utf8');

function scheduleRow(start, props = {}) {
    return {
        start,
        time: '00:15',
        weekday: 6,
        course: { title: 'Учебный курс', url: 'https://example.test/course' },
        directions: [{ slug: 'grammar', name: 'Грамматика' }],
        teacher: 'Преподаватель 1',
        ...props,
    };
}

async function render(rows) {
    let output;
    let inputHandler;
    let onRender;
    const rendered = new Promise(resolve => { onRender = resolve; });
    const root = {
        set innerHTML(html) { output = html; onRender(); },
        addEventListener(event, callback) {
            if (event === 'input') inputHandler = callback;
        },
    };
    const dropdown = () => ({
        value: '',
        appendChild() {},
        addEventListener(event, callback) {
            assert.equal(event, 'change');
            this.onChange = callback;
        },
    });
    const direction = dropdown();
    const teacher = dropdown();
    const nodes = {
        'sw-schedule': root,
        'sw-filter-direction': direction,
        'sw-filter-teacher': teacher,
    };
    const window = { addEventListener() {} };
    window.parent = window;

    runInNewContext(script, {
        document: {
            currentScript: { dataset: { feedUrl: '/api/public/schedule', bookUrl: '/api/public/schedule/book' } },
            getElementById: id => nodes[id],
            createElement: () => ({}),
        },
        window,
        fetch: async url => {
            assert.equal(url, '/api/public/schedule');
            return { ok: true, json: async () => ({ data: rows }) };
        },
    });
    await rendered;

    return {
        html: () => output,
        selectTeacher(value) { teacher.value = value; teacher.onChange(); },
        typeBookingEmail(token, value) {
            inputHandler?.({ target: {
                value,
                matches: selector => selector === '.sw-email-input',
                closest: selector => selector === '.sw-book' ? { getAttribute: name => name === 'data-token' ? token : null } : null,
            } });
        },
    };
}

function dates(html) {
    return [...html.matchAll(/<time datetime="([^"]+)">([^<]+)<\/time>/gu)].map(match => match.slice(1));
}

test('repeating classes keep distinct dates across a year change and the UTC day boundary', async () => {
    const starts = ['2030-12-28T00:15:00+03:00', '2031-01-04T00:15:00+03:00'];
    const h = await render(starts.map(start => scheduleRow(start)));

    assert.deepEqual(dates(h.html()), [
        [starts[0], '28.12.2030'],
        [starts[1], '04.01.2031'],
    ]);
    assert.equal(h.html().match(/class="sw-time">00:15/gu).length, 2);
    assert.equal(h.html().match(/<h3>Суббота<\/h3>/gu).length, 1);
});

test('filtering preserves dated and undated rows without changing bookings', async () => {
    const date = '2031-01-04T00:15:00+03:00';
    const h = await render([
        scheduleRow(date, { bookable: true, book_token: 'fixture' }),
        scheduleRow(null),
        scheduleRow('2031-01-11T00:15:00+03:00', { teacher: 'Преподаватель 2' }),
    ]);

    h.selectTeacher('Преподаватель 1');
    assert.equal(h.html().match(/class="sw-row"/gu).length, 2);
    assert.deepEqual(dates(h.html()), [[date, '04.01.2031']]);
    assert.match(h.html(), /class="sw-book" data-token="fixture"/u);
});

test('filter changes never replace loading or fetch failure with an empty schedule', async () => {
    let output = '<p class="sw-state">Загрузка расписания…</p>';
    let completeFetch;
    const pending = new Promise(resolve => { completeFetch = resolve; });
    const root = { set innerHTML(html) { output = html; } };
    const dropdown = () => ({
        value: '', appendChild() {},
        addEventListener(event, callback) { this.onChange = callback; },
    });
    const direction = dropdown();
    const teacher = dropdown();
    const nodes = { 'sw-schedule': root, 'sw-filter-direction': direction, 'sw-filter-teacher': teacher };
    const window = { addEventListener() {} };
    window.parent = window;
    runInNewContext(script, {
        document: {
            currentScript: { dataset: { feedUrl: '/api/public/schedule' } },
            getElementById: id => nodes[id],
            createElement: () => ({}),
        },
        window,
        fetch: url => {
            assert.equal(url, '/api/public/schedule');
            return pending;
        },
    });
    teacher.value = 'Преподаватель 1';
    teacher.onChange();
    assert.match(output, /Загрузка расписания/);
    completeFetch({ ok: false, status: 503 });
    await new Promise(resolve => setImmediate(resolve));
    assert.match(output, /Не удалось загрузить расписание/);
    direction.value = 'grammar';
    direction.onChange();
    assert.match(output, /Не удалось загрузить расписание/);
    teacher.value = '';
    teacher.onChange();
    assert.match(output, /Не удалось загрузить расписание/);
});

test('booking email draft survives teacher filters without making a booking', async () => {
    const h = await render([
        scheduleRow(null, { bookable: true, book_token: 'draft-fixture' }),
        scheduleRow(null, { teacher: 'Преподаватель 2' }),
    ]);
    h.typeBookingEmail('draft-fixture', 'student@example.test');
    h.selectTeacher('Преподаватель 2');
    assert.doesNotMatch(h.html(), /data-token="draft-fixture"/u);
    h.selectTeacher('Преподаватель 1');
    assert.match(h.html(), /value="student@example\.test"/u);
});
