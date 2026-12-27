// H9299 — recovery matrix for the Lila exercises: 10 exercises × 7 checks.
//
// Every cell: a healthy load, an injected failure, one localized error with a
// single Retry handler, Enter on the focused button, the resource back, the
// same number of cards or fields, Reset, no POST, no external network.
//
//   node --test tests/Browser/lila-exercise-retry-matrix.spec.mjs
//   LILA_RETRY_MATRIX_OUT=build/lila-retry-matrix node --test …   → results.json + results.md
//   LILA_RETRY_MATRIX_MUTATION=retry-handler-removed node --test … → negative control, must go red
//
// Shares tests/Browser/helpers/lila-retry.mjs; reuses the checks of PR 5372, 5346 and 5356.
import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { after, test } from 'node:test';
import { chromium } from 'playwright';
import { baseline, expectFailed, expectRecovered, openExercise } from './helpers/lila-retry.mjs';

const MATCH_RESET = /^(Заново|Reset)$/;
const CLOZE_RESET = /^Заново$/;
const CARDS_MESSAGE = { ru: /Не удалось загрузить карточки/, en: /Could not load the cards/ };
const TASK_MESSAGE = { ru: /Не удалось загрузить задание/, en: /Could not load the exercise/ };
const RETRY_LABEL = { ru: 'Повторить загрузку', en: 'Retry loading' };
const matchAssets = [
    { path: '/lila/match/engine.js', file: 'lila/match/engine.js' },
    { path: '/lila/match/engine.css', file: 'lila/match/engine.css' },
];
const clozeAssets = [
    { path: '/lila/cloze/engine.js', file: 'lila/cloze/engine.js' },
    { path: '/lila/cloze/engine.css', file: 'lila/cloze/engine.css' },
];
const rootsData = {
    data: '/lila/roots/data.js',
    dataFile: 'lila/roots/data.js',
    engine: '/lila/match/engine.js',
    emptyBody: 'window.ROOT_BANDS = {top25: [], top50: [], top100: []};',
};
const cards = equals => ({ selector: '#app .card', equals });
const fields = equals => ({ role: 'combobox', equals });

// set: 'acceptance' = the ten exercises under review (PR 5372, 5346, 5356 and
// the Top-50 sibling); 'supplementary' = same contract, not counted in the 70.
const EXERCISES = [
    {
        id: 'varnamala-pilot', set: 'acceptance', path: '/lila/varnamala/pilot/', html: 'lila/varnamala/pilot/index.html',
        assets: [
            { path: '/lila/varnamala/engine.js', file: 'lila/varnamala/engine.js' },
            { path: '/lila/varnamala/engine.css', file: 'lila/varnamala/engine.css' },
            { path: '/lila/varnamala/rive-bridge.js', file: 'lila/varnamala/rive-bridge.js' },
            { path: '/lila/locale.js', file: 'lila/locale.js' },
        ],
        data: '/lila/varnamala/data.js', dataFile: 'lila/varnamala/data.js', engine: '/lila/varnamala/engine.js',
        emptyBody: 'window.VARNAMALA_PILOT = {aksaras: []};',
        retry: '#vm-retry', locales: ['ru', 'en'],
        heading: { ru: 'Живые акшары', en: 'Living akṣaras' },
        message: TASK_MESSAGE, retryLabel: RETRY_LABEL,
        count: { selector: '.vm-strip button', equals: 10 }, reset: null,
        // The pilot has no Reset: the second akṣara is chosen from the keyboard instead (PR 5372).
        afterRecover: async session => {
            const letter = session.page.locator('.vm-strip button').nth(1);
            await letter.focus();
            await session.page.keyboard.press('Enter');
            const current = await letter.getAttribute('aria-current');
            assert.equal(current, 'true', 'a letter is selectable after recovery');
            return 'letter 2 aria-current=true';
        },
    },
    {
        id: 'roots-top-25', set: 'acceptance', path: '/lila/roots/top-25/', html: 'lila/roots/top-25/index.html',
        assets: matchAssets, ...rootsData,
        retry: '#roots-retry', locales: ['ru'], heading: { ru: 'Топ-25 корней' },
        message: CARDS_MESSAGE, retryLabel: RETRY_LABEL, count: cards(50), reset: MATCH_RESET,
    },
    {
        id: 'roots-top-50', set: 'acceptance', path: '/lila/roots/top-50/', html: 'lila/roots/top-50/index.html',
        assets: matchAssets, ...rootsData,
        retry: '#roots-retry', locales: ['ru'], heading: { ru: 'Топ-50 корней' },
        message: CARDS_MESSAGE, retryLabel: RETRY_LABEL, count: cards(20), reset: MATCH_RESET,
    },
    {
        id: 'roots-top-100', set: 'acceptance', path: '/lila/roots/top-100/', html: 'lila/roots/top-100/index.html',
        assets: matchAssets, ...rootsData,
        retry: '#roots-retry', locales: ['ru'], heading: { ru: 'Топ-100 корней' },
        message: CARDS_MESSAGE, retryLabel: RETRY_LABEL, count: cards(20), reset: MATCH_RESET,
    },
    {
        id: 'ligatures-top-10', set: 'acceptance', path: '/lila/ligatures/top-10/', html: 'lila/ligatures/top-10/index.html',
        assets: [...matchAssets, { path: '/lila/locale.js', file: 'lila/locale.js' }],
        data: '/lila/ligatures/data.js', dataFile: 'lila/ligatures/data.js', engine: '/lila/match/engine.js',
        emptyBody: 'window.LIGATURE_BANDS = {top10: [], top50: [], top200: []};',
        retry: '#ligatures-retry', locales: ['ru', 'en'],
        heading: { ru: 'Топ-10 лигатур', en: 'Top-10 ligatures' },
        message: CARDS_MESSAGE, retryLabel: RETRY_LABEL, count: cards(20), reset: MATCH_RESET,
    },
    {
        id: 'ligatures-top-200', set: 'acceptance', path: '/lila/ligatures/top-200/', html: 'lila/ligatures/top-200/index.html',
        assets: matchAssets,
        data: '/lila/ligatures/data.js', dataFile: 'lila/ligatures/data.js', engine: '/lila/match/engine.js',
        emptyBody: 'window.LIGATURE_BANDS = {top10: [], top50: [], top200: []};',
        retry: '#ligatures-retry', locales: ['ru'], heading: { ru: 'Топ-200 лигатур' },
        message: CARDS_MESSAGE, retryLabel: RETRY_LABEL, count: cards(20), reset: MATCH_RESET,
    },
    {
        id: 'ligatures-top-50', set: 'acceptance', path: '/lila/ligatures/top-50/', html: 'lila/ligatures/top-50/index.html',
        assets: matchAssets,
        data: '/lila/ligatures/data.js', dataFile: 'lila/ligatures/data.js', engine: '/lila/match/engine.js',
        emptyBody: 'window.LIGATURE_BANDS = {top10: [], top50: [], top200: []};',
        retry: '#ligatures-retry', locales: ['ru'], heading: { ru: 'Топ-50 лигатур' },
        message: CARDS_MESSAGE, retryLabel: RETRY_LABEL, count: cards(20), reset: MATCH_RESET,
    },
    ...[
        ['verb-fill', 'Выберите нужный глагол', 11],
        ['demonstrative-pronouns', 'Указательные местоимения', 12],
        ['interrogative-accusative', 'Вопросительные местоимения: номинатив и аккузатив', 16],
    ].map(([slug, heading, equals]) => ({
        id: 'cloze-' + slug, set: 'acceptance', path: '/lila/cloze/' + slug + '/', html: 'lila/cloze/' + slug + '/index.html',
        assets: clozeAssets, data: null, engine: '/lila/cloze/engine.js',
        retry: '#cloze-retry', locales: ['ru'], heading: { ru: heading },
        message: TASK_MESSAGE, retryLabel: RETRY_LABEL, count: fields(equals), reset: CLOZE_RESET,
    })),
    {
        id: 'cloze-root-rank', set: 'supplementary', path: '/lila/cloze/root-rank/', html: 'lila/cloze/root-rank/index.html',
        assets: [...clozeAssets, { path: '/lila/locale.js', file: 'lila/locale.js' }],
        data: '/lila/roots/data.js', dataFile: 'lila/roots/data.js', engine: '/lila/cloze/engine.js',
        emptyBody: rootsData.emptyBody,
        retry: '#root-rank-retry', locales: ['ru', 'en'],
        heading: { ru: 'Угадайте ранг корня', en: "Guess the root's frequency rank" },
        message: TASK_MESSAGE, retryLabel: RETRY_LABEL, count: fields(25), reset: { ru: CLOZE_RESET, en: /^Start over$/ },
    },
];

const MUTATION = process.env.LILA_RETRY_MATRIX_MUTATION || null;
const MUTATION_TARGET = process.env.LILA_RETRY_MATRIX_MUTATION_TARGET || EXERCISES[0].id;

const results = [];
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });

after(async () => {
    await browser.close();
    const table = render(results);
    console.log('\n' + table);
    if (process.env.LILA_RETRY_MATRIX_OUT) {
        await mkdir(process.env.LILA_RETRY_MATRIX_OUT, { recursive: true });
        await writeFile(process.env.LILA_RETRY_MATRIX_OUT + '/results.json', JSON.stringify({
            generatedAt: new Date().toISOString(),
            sha: process.env.GIT_SHA || null,
            node: process.version,
            chromium: browser.version(),
            mutation: process.env.LILA_RETRY_MATRIX_MUTATION || null,
            results,
        }, null, 2) + '\n');
        await writeFile(process.env.LILA_RETRY_MATRIX_OUT + '/results.md', table + '\n');
    }
});

// The data script where there is one; the three cloze exercises carry their data inline.
const primary503 = exercise => [exercise.data || exercise.engine, '503'];
const engine503 = exercise => [exercise.engine, '503'];

const CHECKS = [
    { id: 'data-503', needsData: true, run: (s, e, l) => recover(s, e, l, primary503(e)) },
    { id: 'empty-data', needsData: true, run: (s, e, l) => recover(s, e, l, [e.data, 'empty']) },
    { id: 'invalid-json', needsData: true, run: (s, e, l) => recover(s, e, l, [e.data, 'invalid']) },
    { id: 'engine-503', run: (s, e, l) => recover(s, e, l, engine503(e)) },
    { id: 'double-failure', run: (s, e, l) => recover(s, e, l, primary503(e), { twice: true }) },
    {
        id: 'locale-kept',
        // EN where the exercise has it; otherwise the document language must not drift.
        locale: exercise => (exercise.locales.includes('en') ? 'en' : 'ru'),
        run: (s, e, l) => recover(s, e, l, primary503(e)),
    },
    { id: 'enter-recovery', run: (s, e, l) => recover(s, e, l, engine503(e)) },
];

for (const exercise of EXERCISES) {
    for (const check of CHECKS) {
        test([exercise.id, check.id].join(' · '), async t => {
            const row = { exercise: exercise.id, set: exercise.set, url: 'http://lila.test' + exercise.path, check: check.id, result: null, reason: null, evidence: null };
            results.push(row);
            if (check.needsData && !exercise.data) {
                row.result = 'N/A';
                row.reason = 'нет отдельного ресурса данных: условие встроено в документ, сбой данных нечем вызвать';
                return t.skip(row.reason);
            }
            const locale = check.locale?.(exercise);
            const session = await openExercise(browser, exercise, { locale });
            if (MUTATION && exercise.id === MUTATION_TARGET) session.mutate(MUTATION);
            try {
                const evidence = await check.run(session, exercise, locale || 'ru');
                row.result = 'PASS';
                row.evidence = evidence;
                if (session.mutation()) {
                    row.result = 'FAIL';
                    row.reason = 'negative control did not bite: the cell passed without the Retry handler';
                    throw new Error(row.reason);
                }
            } catch (error) {
                row.result = 'FAIL';
                row.reason = error.name + ': ' + String(error.message).split('\n')[0];
                row.evidence = { blocked: session.log.blocked.length, ...error.evidence };
                throw error;
            } finally {
                await session.close();
            }
        });
    }
}

/** One failure, Enter on the focused Retry button, the resource back, Reset. */
async function recover(session, exercise, locale, [asset, mode], { twice = false } = {}) {
    await session.goto();
    const before = await baseline(session, exercise);
    assert.equal(before.heading, exercise.heading[locale], 'healthy heading in the selected language');
    session.fail(asset, mode);
    await session.reload();
    const failed = await expectFailed(session, exercise, before, locale);
    if (twice) {
        assert.ok(await session.focusRetry() > 0, 'Tab reaches the Retry button after the first failure');
        await session.pressEnter();
        // Still down: the second consecutive failure must look and wire exactly like the first.
        await expectFailed(session, exercise, before, locale);
    }
    const tabs = await session.focusRetry();
    assert.ok(tabs > 0, 'Tab reaches the Retry button');
    session.restore();
    const navigations = await session.pressEnter();
    assert.equal(navigations, 1, 'one Enter press is exactly one navigation — no second handler fires');
    await expectRecovered(session, exercise, before);
    let reset = 'n/a — no Reset control in this exercise';
    if (exercise.reset) {
        reset = await session.resetByKeyboard(exercise.reset[locale] || exercise.reset);
        assert.equal(reset, before.count, 'Reset keeps the same number of cards or fields');
    } else if (exercise.afterRecover) {
        reset = await exercise.afterRecover(session);
    }
    // The whole session, healthy loads included: nothing may have left the static issuer.
    assert.deepEqual(session.log.blocked.filter(line => line.startsWith('non-GET')), [], 'no POST or other non-GET request in the whole session');
    return {
        heading: before.heading, count: before.count, tabs, navigations, reset,
        payloadErrors: failed.errors.map(error => error.message + ' @ ' + error.filename),
        blocked: [...new Set(session.log.blocked)],
    };
}

function render(rows) {
    const escape = value => String(value ?? '').replace(/\|/g, '\\|');
    const lines = [
        '| # | exercise | URL | check | result | reason / evidence |',
        '|---|----------|-----|-------|--------|---------------------|',
    ];
    rows.forEach((row, n) => {
        const evidence = row.evidence ? `tabs=${row.evidence.tabs} nav=${row.evidence.navigations} count=${row.evidence.count} reset=${row.evidence.reset}` : '';
        lines.push(`| ${n + 1} | ${row.exercise} | ${row.url} | ${row.check} | ${row.result} | ${escape(row.reason || evidence)} |`);
    });
    const acceptance = rows.filter(row => row.set === 'acceptance');
    const count = (set, result) => set.filter(row => row.result === result).length;
    lines.push('', `Acceptance set: ${acceptance.length} cells — PASS ${count(acceptance, 'PASS')}, FAIL ${count(acceptance, 'FAIL')}, N/A ${count(acceptance, 'N/A')}.`,
        `Supplementary: ${rows.length - acceptance.length} cells — PASS ${count(rows.filter(r => r.set === 'supplementary'), 'PASS')}, FAIL ${count(rows.filter(r => r.set === 'supplementary'), 'FAIL')}.`);
    return lines.join('\n');
}
