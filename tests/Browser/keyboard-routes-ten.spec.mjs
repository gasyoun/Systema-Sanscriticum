// H9302 — keyboard focus regression over ten routes: five student (cabinet) and five public.
//
// Every page is the real markup of this SHA. Blade routes are rendered offline by
// tests/Browser/fixtures/keyboard-routes-ten-fixture.php (real HTTP kernel, in-memory
// SQLite, one synthetic student, one synthetic landing page); the lecture and the Lila
// table are static files from public/. Nothing reaches a server or a network: every
// request is answered from memory or blocked and recorded, every non-GET is blocked.
//
//   npm ci && npm run build
//   PHP_BINARY=/opt/homebrew/opt/php@8.3/bin/php CHROMIUM_PATH="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome" \
//     node --test tests/Browser/keyboard-routes-ten.spec.mjs
//   KEYBOARD_ROUTES_OUT=build/keyboard-routes …   → results.json + results.md (every stop, every status)
//   KEYBOARD_ROUTES_MUTATION=hidden-field …       → negative control: the served copy of /login moves a field
//                                                   off-screen; the run MUST report FAIL and exit non-zero
//   KEYBOARD_ROUTES_STRICT=1 …                    → any measured FAIL fails the run (after the product fixes land)
//
// Statuses: PASS · FAIL (with a trace) · N/A (with the reason) · ERROR (scenario not executed) · BLOCKED (route not rendered).
// A check that could not be measured is never PASS. Default run guards: the closed
// containers (PR 5208, 5309), the slide link (PR 5214), the Lila table card (PR 5774) and
// the contract of the traversal itself; the rest is measured into the results file.
// Page primitives: helpers/keyboard-routes-page.mjs, scenarios: helpers/keyboard-routes-scenarios.mjs.
import assert from 'node:assert/strict';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { chromium } from 'playwright';
import { openPage, publicFile, renderRoutes } from './helpers/keyboard-routes-page.mjs';
import { activationScenario, attempt, configureScenarios, escapeScenario, lilaReplacement, newResult, results, traversalScenario } from './helpers/keyboard-routes-scenarios.mjs';

const lecture = '/lectures/sakralnaia-geografiia-indii-1-040326/';
const table = '/lila/table/masc-i-nominative/';
const WIDTHS = [320, 390, 1280];
const MODIFIER = process.platform === 'darwin' ? 'Meta' : 'Control';
const MUTATION = process.env.KEYBOARD_ROUTES_MUTATION || '';
const STRICT = process.env.KEYBOARD_ROUTES_STRICT === '1';

const ROUTES = [
    { id: 'S1', url: '/dvaram', role: 'student', title: 'Личный кабинет',
        dialogs: [{ name: 'тур по кабинету', trigger: 'button[x-on\\:click*="open-cabinet-tour"]', panel: '[data-testid="cabinet-tour"]' }] },
    { id: 'S2', url: '/dvaram/help', role: 'student', title: 'Как пользоваться' },
    { id: 'S3', url: '/dvaram/faq', role: 'student', title: 'Вопросы и ответы' },
    { id: 'S4', url: '/messages', role: 'student', title: 'Уведомления и рассылки' },
    { id: 'S5', url: '/dvaram/koloda', role: 'student', title: 'Карточки' },
    { id: 'P1', url: '/', role: 'guest', title: 'Главная' },
    { id: 'P2', url: '/login', role: 'guest', title: 'Вход' },
    { id: 'P3', url: '/materialy', role: 'guest', title: 'Материалы' },
    { id: 'P4', url: '/h9302-promo-heroes', role: 'guest', title: 'Промо-лендинг: закрытые панели (PR 5208, 5309)',
        dialogs: [
            { name: 'закрытая мобильная панель', trigger: 'button:has-text("ХОЧУ НА КУРС")' },
            { name: 'закрытая мобильная форма', trigger: 'button:has-text("Открыть синтетическую форму")' },
        ] },
    { id: 'P5', url: lecture, role: 'guest', title: 'Лекция: ссылки на слайды (PR 5214)', static: true },
];


// The last element of the Tab order before the focus leaves the document, locked per route and width
// from the clean run of this SHA (2026-12-27). A layout change moves it: re-measure, do not guess.
const CONSENT = 'button "Принять аналитику"';
const CHAT = 'button#scw-toggle "Открыть чат с поддержкой"';
const EITHER_HOME = [CONSENT, CHAT];
const EXPECTED_LAST = {
    'S1@320': CONSENT, 'S1@390': CONSENT, 'S1@1280': CONSENT,
    'S2@320': CONSENT, 'S2@390': CONSENT, 'S2@1280': CONSENT,
    'S3@320': CONSENT, 'S3@390': CONSENT, 'S3@1280': CONSENT,
    'S4@320': CONSENT, 'S4@390': CONSENT, 'S4@1280': CONSENT,
    'S5@320': CONSENT, 'S5@390': CONSENT, 'S5@1280': CONSENT,
    // The home page ends on the support chat button when its script has loaded, otherwise on the consent button.
    'P1@320': EITHER_HOME, 'P1@390': EITHER_HOME, 'P1@1280': EITHER_HOME,
    'P2@320': CONSENT, 'P2@390': CONSENT, 'P2@1280': CONSENT,
    'P3@320': CONSENT, 'P3@390': CONSENT, 'P3@1280': CONSENT,
    'P4@320': CONSENT, 'P4@390': CONSENT, 'P4@1280': CONSENT,
    'P5@320': 'a "Слайд 30. Детали ритуала тарпаны: большой палец,"',
    'P5@390': 'a "Слайд 30. Детали ритуала тарпаны: большой палец,"',
    'P5@1280': 'a "1:59:57"',
};


// The negative control, applied to the SERVED copy only (resources/ are never touched).
const MUTATIONS = {
    'hidden-field': {
        route: 'P2',
        html: html => html.replace('</body>', '<script>addEventListener("load", function () {'
            + 'var field = document.getElementById("email") || document.querySelector("form input:not([type=hidden])");'
            + 'if (field) { var box = field.closest("label") || field.parentElement; box.style.position = "fixed"; box.style.left = "-9999px";'
            + 'if (field.labels && field.labels[0]) field.labels[0].style.visibility = "hidden"; }'
            + '});</script></body>'),
    },
};


configureScenarios({ modifier: MODIFIER, lecture, table, expectedLast: EXPECTED_LAST });

function toMarkdown(rows, routes, mutation, table) {
    const cell = (id, width) => rows.filter(row => row.id === id && row.width === width).map(row => `${row.scenario}: ${row.status}`).join('<br>') || '—';
    const lines = ['# H9302 — keyboard routes results', '',
        '_Generated by tests/Browser/keyboard-routes-ten.spec.mjs; every row is one measured scenario._' + (mutation ? ` Negative control \`${mutation}\`.` : ''), '',
        '| ID | URL | Роль | Маршрут | 320 px | 390 px | 1280 px | Последний элемент Tab (390 px) |', '|---|---|---|---|---|---|---|---|'];
    for (const route of routes) {
        const last = rows.find(row => row.id === route.id && row.width === 390 && row.scenario === 'traversal')?.stops?.at(-1) ?? '—';
        lines.push(`| ${route.id} | ${route.url} | ${route.role} | ${route.title} | ${cell(route.id, 320)} | ${cell(route.id, 390)} | ${cell(route.id, 1280)} | ${last} |`);
    }
    lines.push(`| L1 | ${table} | guest | Lila table: замена карточки (PR 5774) | — | ${cell('L1', 390)} | ${cell('L1', 1280)} | — |`, '',
        '## Statuses per check', '', '| ID | px | Scenario | Check | Status | Detail |', '|---|---|---|---|---|---|');
    for (const row of rows) {
        for (const [check, value] of Object.entries(row.checks)) {
            lines.push(`| ${row.id} | ${row.width} | ${row.scenario} | ${check} | ${value.status} | ${String(value.detail).replaceAll('|', '/')} |`);
        }
    }
    lines.push('', '## Status counts', '', `PASS ${rows.filter(row => row.status === 'PASS').length} · FAIL ${rows.filter(row => row.status === 'FAIL').length} · N/A ${rows.filter(row => row.status === 'N/A').length} · BLOCKED ${rows.filter(row => row.status === 'BLOCKED').length} of ${rows.length}`);
    return lines.join('\n') + '\n';
}


test('ten routes keep a usable keyboard order at 320, 390 and 1280 px', async () => {
    const rendered = renderRoutes();
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || process.env.CHROMIUM_BIN
        || process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || process.env.CHROMIUM_EXECUTABLE || undefined });
    const mutation = MUTATION ? MUTATIONS[MUTATION] : null;
    assert.ok(!MUTATION || mutation, 'Unknown KEYBOARD_ROUTES_MUTATION ' + MUTATION);
    const lectureHtml = readFileSync(publicFile(lecture), 'utf8');
    try {
        const session = async (route, width) => {
            const log = { blocked: [], pageErrors: [], requests: [] };
            const html = route.static ? null : mutation && mutation.route === route.id ? mutation.html(rendered[route.id].html) : rendered[route.id].html;
            return openPage(browser, route, html, width, log);
        };
        for (const route of ROUTES) {
            for (const width of WIDTHS) {
                if (!route.static && !rendered[route.id]) {
                    results.push({ ...newResult(route, width, 'traversal'), status: 'BLOCKED', reason: 'Route not rendered by the fixture' });
                    continue;
                }
                let opened = await session(route, width);
                const traversal = await attempt(route, width, 'traversal', async () => {
                    const result = await traversalScenario(opened.page, route, width);
                    result.blocked = opened.log.blocked;
                    result.pageErrors = opened.log.pageErrors;
                    return result;
                });
                results.push(traversal);
                await opened.context.close();
                if (width === 320) continue;
                opened = await session(route, width);
                results.push(await attempt(route, width, 'activation', () => activationScenario(opened.page, route, width, opened.context, opened.log)));
                await opened.context.close();
                opened = await session(route, width);
                results.push(await attempt(route, width, 'escape', () => escapeScenario(opened.page, route, width, route.static ? lectureHtml : rendered[route.id].html)));
                await opened.context.close();
            }
        }

        // Lila table at 390 and 1280 (addendum to Uprava#9585).
        for (const width of [390, 1280]) {
            const opened = await session({ id: 'L1', url: table, static: true }, width);
            results.push(await attempt({ id: 'L1', url: table, role: 'guest' }, width, 'lila-card-replacement', () => lilaReplacement(opened.page)));
            await opened.context.close();
        }

        const allFailures = results.flatMap(row => row.failures.map(failure => ({ ...failure, id: row.id, width: row.width, scenario: row.scenario })));
        if (process.env.KEYBOARD_ROUTES_OUT) {
            mkdirSync(process.env.KEYBOARD_ROUTES_OUT, { recursive: true });
            const name = join(process.env.KEYBOARD_ROUTES_OUT, 'results' + (MUTATION ? '.mutation' : ''));
            writeFileSync(name + '.json', JSON.stringify(results, null, 1));
            writeFileSync(name + '.md', toMarkdown(results, ROUTES, MUTATION, table));
        }
        const counted = status => results.filter(row => row.status === status).length;
        console.log(`[h9302] routes=${ROUTES.length} results=${results.length} PASS=${counted('PASS')} FAIL=${counted('FAIL')} N/A=${counted('N/A')} ERROR=${counted('ERROR')} BLOCKED=${counted('BLOCKED')}`
            + (MUTATION ? ` mutation=${MUTATION}` : ''));
        for (const row of results) {
            if (row.status === 'FAIL') console.log(`[h9302] FAIL ${row.id} ${row.width}px ${row.scenario}: ` + row.failures.map(failure => failure.check).join(', '));
            if (row.status === 'ERROR') console.log(`[h9302] ERROR ${row.id} ${row.width}px ${row.scenario}: ${row.failures.map(failure => failure.detail).join('; ')}`);
            if (row.status === 'N/A') console.log(`[h9302] N/A ${row.id} ${row.width}px ${row.scenario}: ${row.reason}`);
            if (row.scenario === 'traversal') console.log(`[h9302] last ${row.id} ${row.width}px (${row.stops.length} stops): ${row.stops.at(-1)}`);
        }

        // Negative control: the injected hidden field must be reported on every width.
        if (mutation) {
            const detected = allFailures.filter(failure => failure.id === mutation.route && /closed-container|offscreen|active-after-load/.test(failure.check));
            assert.ok(detected.length >= WIDTHS.length, 'The injected hidden field was not detected: ' + JSON.stringify(detected));
            assert.fail(`Negative control ${MUTATION}: ${detected.length} detected failures on ${mutation.route} (the run must be red)`);
        }
        // Regression guards: the merged fixes and the contract of the traversal itself. Everything
        // else (Tab order end, off-screen stops, indicator, contrast, dialogs) is measured into the
        // results and enforced by KEYBOARD_ROUTES_STRICT=1.
        const guard = name => allFailures.filter(failure => failure.check.split(':')[0] === name);
        const structural = results.filter(row => ['BLOCKED', 'ERROR'].includes(row.status)
            || row.scenario === 'traversal' && row.stops.length < 3);
        assert.deepEqual(structural.map(row => `${row.id}@${row.width} ${row.scenario} ${row.status} ${row.failures[0]?.detail ?? row.reason ?? ''}`), [],
            'Every route renders, every scenario executes and every traversal records at least three stops');
        assert.deepEqual(guard('closed-container').map(failure => `${failure.id}@${failure.width} ${failure.detail}`), [], 'No focus stop inside a closed or aria-hidden container (PR 5208, 5309)');
        assert.deepEqual(guard('slide-link-modifier').map(failure => failure.detail), [], MODIFIER + '+Enter on a slide link must open a new tab without replacing the current one (PR 5214)');
        assert.deepEqual(guard('replacement-keeps-focus').map(failure => failure.detail), [], 'Replacing a Lila table card must not drop the focus to BODY (PR 5774)');
        if (STRICT) {
            assert.deepEqual(allFailures.map(failure => `${failure.id} ${failure.width} ${failure.scenario} ${failure.check}`), [], 'Strict mode: every measured check must pass');
        }
    } finally {
        await browser.close();
    }
});
