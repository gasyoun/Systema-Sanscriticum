import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync, copyFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
import { chromium } from 'playwright';

const script = fileURLToPath(new URL('../../scripts/build_root_drill_data.py', import.meta.url));
const origin = 'http://fixture.invalid';
const levels = [[25, 25], [50, 10], [100, 10]];

function buildFixture(rows, incomplete) {
    const dir = mkdtempSync(join(tmpdir(), 'root-drill-fixture-'));
    const generator = join(dir, 'scripts', 'build_root_drill_data.py');
    const tsv = join(dir, 'database', 'seeders', 'data', 'roots_frequency_ru.tsv');
    const output = join(dir, 'public', 'lila', 'roots', 'data.js');
    try {
        for (const file of [generator, tsv, output]) mkdirSync(dirname(file), { recursive: true });
        copyFileSync(script, generator);
        const header = ['rank', 'root_devanagari', 'root_iast', 'gloss_ru', 'top_form', 'grammar_class', 'coverage_pct'];
        const invented = Array.from({ length: rows }, (_, i) => {
            const rank = i + 1;
            return [
                rank, 'धातु ' + rank, 'fixture-root-' + rank,
                incomplete && rank === 60 ? '' : 'fixture-gloss-' + rank,
                incomplete && rank === 2 ? '' : incomplete && rank === 29 ? '  ' : 'fixture-form-' + rank,
                'fixture-class', rank / 2,
            ].join('\t');
        });
        writeFileSync(tsv, [header.join('\t'), ...invented].join('\n') + '\n');
        const launch = args => spawnSync(process.env.PYTHON || 'python3', [generator, ...args], { encoding: 'utf8' });
        const run = launch([]);
        assert.ifError(run.error);
        if (run.status !== 0) return { status: run.status, stderr: run.stderr };
        const js = readFileSync(output, 'utf8');
        const check = launch(['--check']);
        assert.ifError(check.error);
        assert.equal(check.status, 0, check.stderr);
        const globals = {};
        runInNewContext(js, globals);
        return { status: 0, js, bands: JSON.parse(JSON.stringify(globals.ROOT_BANDS)) };
    } finally { rmSync(dir, { recursive: true, force: true }); }
}

test('root-drill generator keeps complete rank-ordered rows and rejects too few', () => {
    const healthy = buildFixture(100, false);
    assert.equal(healthy.status, 0);
    for (const [size] of levels) {
        const band = healthy.bands['top' + size];
        assert.deepEqual(band.map(row => row.rank), Array.from({ length: size }, (_, i) => i + 1));
        assert.equal(band[0].top_form, 'fixture-form-1');
        assert.equal(band.at(-1).top_form, 'fixture-form-' + size);
    }
    const insufficient = buildFixture(102, true);
    assert.notEqual(insufficient.status, 0);
    assert.match(insufficient.stderr, /fixture has only 99 usable rows, need >= 100/);
});

test('generated root drills render only usable word forms while keeping N and original ranks', async t => {
    const fixture = buildFixture(103, true);
    assert.equal(fixture.status, 0);

    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });
    try {
        for (const [size, perRound] of levels) {
            await t.test('top-' + size, async () => {
                const path = '/lila/roots/top-' + size + '/';
                const assets = new Map([
                    [path, ['text/html; charset=utf-8', readFileSync(new URL('../../public' + path + 'index.html', import.meta.url), 'utf8')]],
                    ['/lila/roots/data.js', ['text/javascript; charset=utf-8', fixture.js]],
                    ['/lila/match/engine.js', ['text/javascript; charset=utf-8', readFileSync(new URL('../../public/lila/match/engine.js', import.meta.url), 'utf8')]],
                    ['/lila/match/engine.css', ['text/css; charset=utf-8', readFileSync(new URL('../../public/lila/match/engine.css', import.meta.url), 'utf8')]],
                    // The test examines the isolated read-only exercise; no account or telemetry calls.
                    ['/lila/gate.js', ['text/javascript', '']],
                    ['/lila/telemetry.js', ['text/javascript', '']],
                    ['/favicon.ico', ['image/x-icon', '']],
                ]);
                const context = await browser.newContext({ viewport: { width: 390, height: 800 }, serviceWorkers: 'block' });
                try {
                    const rejected = [];
                    const errors = [];
                    await context.route('**/*', route => {
                        const request = route.request();
                        const url = new URL(request.url());
                        const asset = assets.get(url.pathname);
                        if (request.method() === 'GET' && url.origin === origin && asset) {
                            return route.fulfill({ contentType: asset[0], body: asset[1] });
                        }
                        rejected.push(request.method() + ' ' + request.url());
                        return route.abort();
                    });
                    const page = await context.newPage();
                    page.on('pageerror', error => errors.push(error.message));
                    // Deterministic first sample and shuffle make blank rows reproducible.
                    await page.addInitScript(() => { Math.random = () => .999999; });
                    assert.equal((await page.goto(origin + path)).status(), 200);
                    const labels = await page.locator('#app .side-r .card .word').allTextContents();
                    assert.equal(labels.length, perRound);
                    assert.ok(labels.every(text => text.trim()), 'blank visible word form: ' + JSON.stringify(labels));
                    assert.equal(await page.locator('#app .side-l .card').count(), perRound);
                    const expected = Array.from({ length: 103 }, (_, i) => i + 1)
                        .filter(rank => ![2, 29, 60].includes(rank)).slice(0, size);
                    const band = fixture.bands['top' + size];
                    assert.deepEqual(band.map(row => row.rank), expected);
                    assert.deepEqual(labels, expected.slice(0, perRound).map(rank => 'fixture-form-' + rank));
                    for (const row of band) {
                        assert.equal(row.iast, 'fixture-root-' + row.rank);
                        assert.equal(row.gloss_ru, 'fixture-gloss-' + row.rank);
                        assert.equal(row.top_form, 'fixture-form-' + row.rank);
                        assert.equal(row.coverage_pct, row.rank / 2);
                    }
                    assert.deepEqual(errors, []);
                    assert.deepEqual(rejected, []);
                } finally { await context.close(); }
            });
        }
    } finally { await browser.close(); }
});
