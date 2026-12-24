import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

for (const [pack, count] of [['masc-i-nominative', 9], ['verb-conjugation-grid', 20]]) {
    const html = readFileSync(new URL('../../public/lila/table/' + pack + '/index.html', import.meta.url), 'utf8');
    const script = html.match(/<script>\s*([\s\S]*?)<\/script>/)[1];
    const make = engine => {
        let reloads = 0;
        let mounted;
        let onRetry;
        const nodes = {
            app: {},
            'exercise-load-status': { hidden: true },
            'exercise-load-retry': { hidden: true, addEventListener(type, cb) {
                assert.equal(type, 'click');
                onRetry = cb;
            } },
        };
        const window = { location: { reload() { reloads += 1; } }, TableExercise: engine ? { mount(node, cfg) {
            assert.equal(node, nodes.app);
            mounted = cfg;
        } } : undefined };
        runInNewContext(script, { window, TableExercise: window.TableExercise, document: { getElementById: id => nodes[id] } });
        return { nodes, mounted, retry: () => { onRetry(); return reloads; } };
    };

    test(pack + ': offers native retry when engine fails to load', () => {
        assert.match(html, /id="exercise-load-status" role="status" hidden/);
        assert.match(html, /id="exercise-load-retry" type="button" hidden/);
        const result = make(false);
        assert.equal(result.nodes['exercise-load-status'].hidden, false);
        assert.equal(result.nodes['exercise-load-retry'].hidden, false);
        assert.equal(result.retry(), 1);
    });

    test(pack + ': healthy engine receives original card count', () => {
        const result = make(true);
        assert.equal(result.nodes['exercise-load-status'].hidden, true);
        assert.equal(result.nodes['exercise-load-retry'].hidden, true);
        const cfg = result.mounted;
        assert.equal((cfg.cells.length - cfg.fixedRows) * (cfg.cells[0].length - cfg.fixedCols), count);
        assert.ok(cfg.cells.every(row => row.length === cfg.cells[0].length), 'table rows must be rectangular');
        const answers = cfg.cells.slice(cfg.fixedRows).flatMap(row => row.slice(cfg.fixedCols));
        assert.equal(answers.filter(value => typeof value === 'string' && value.trim() !== '').length, count,
            'every fillable cell needs a nonempty answer card');
    });
}
