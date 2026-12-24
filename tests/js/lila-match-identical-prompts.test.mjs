import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const engine = readFileSync(new URL('../../public/lila/match/engine.js', import.meta.url), 'utf8');
const grader = engine.slice(
    engine.indexOf('    function check()'),
    engine.indexOf('    // H4692 — on a solved round'),
);

function check(pairedIds, acceptIdenticalLeftText) {
    const prompts = ['сказать', 'сказать', 'знать'];
    function card(pid, id, text) {
        const flags = new Set();
        const mark = {};
        return {
            dataset: { pid: String(pid), linkId: String(id) },
            classList: { add: flag => flags.add(flag) },
            querySelector: selector => selector === '.word' ? { textContent: text } : mark,
            isCorrect: () => flags.has('correct'),
        };
    }
    const left = prompts.map((text, pid) => card(pid, pid, text));
    const right = pairedIds.map((pid, id) => card(pid, id));
    const score = {};
    let solved = false;
    let recorded = false;
    const cfg = acceptIdenticalLeftText ? { acceptIdenticalLeftText: true } : {};
    runInNewContext(grader + '\ncheck()', {
        board: {
            querySelectorAll: () => left,
            querySelector(selector) {
                const id = selector.match(/data-link-id="(\d+)"/)[1];
                return right[id];
            },
        },
        cfg,
        score,
        totalPairs: left.length,
        itemStats: {},
        feedback: { classList: { toggle(_name, shown) { solved = shown; } } },
        clearMark() {},
        updateCardName() {},
        timerStop() {},
        exposeRoundResult() { recorded = true; },
    });
    return { score: score.textContent, solved, recorded, accepted: left.map(item => item.isCorrect()) };
}

test('match allows identical left labels to be interchanged only when requested', () => {
    assert.deepEqual(check([1, 0, 2], true), {
        score: 'Верно 3 / 3', solved: true, recorded: true, accepted: [true, true, true],
    });
    assert.deepEqual(check([2, 0, 1], true), {
        score: 'Верно 1 / 3', solved: false, recorded: false, accepted: [false, true, false],
    });
    assert.deepEqual(check([1, 0, 2], false), {
        score: 'Верно 1 / 3', solved: false, recorded: false, accepted: [false, false, true],
    });
    assert.deepEqual(check([0, 1, 2], false), {
        score: 'Верно 3 / 3', solved: true, recorded: true, accepted: [true, true, true],
    });
});
