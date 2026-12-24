import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/student/lesson.blade.php', import.meta.url), 'utf8');
const switchMethod = blade.match(/\n         selectPlayer\(next\) \{[\s\S]*?\n         \},/)?.[0] ?? '';
const clickHandlers = new Map(
    Array.from(blade.matchAll(/<button type="button" @click="([^"]+)" :class="player === '(youtube|rutube|vk|kinescope)'/g),
        ([, action, player]) => [player, action]),
);

function mockLesson(initial, sources) {
    const changes = [];
    const frames = new Map(sources.map(player => {
        let src = '/c/sample-course/u/42/video/' + player;
        return [player + '-player', {
            dataset: {},
            getAttribute(name) {
                assert.equal(name, 'src');
                return src;
            },
            setAttribute(name, value) {
                assert.equal(name, 'src');
                src = value;
                changes.push([player, value]);
            },
        }];
    }));
    const document = { getElementById: id => frames.get(id) ?? null };
    const state = runInNewContext('({ player: ' + JSON.stringify(initial) + ', ' + switchMethod + ' })', { document });

    return {
        state, changes,
        src: player => frames.get(player + '-player').getAttribute('src'),
        click(player) {
            assert.ok(clickHandlers.has(player), 'Missing actual Blade switch button for ' + player);
            runInNewContext('with (lesson) { ' + clickHandlers.get(player) + ' }', { lesson: state });
        },
    };
}

test('switching recording hosts stops the old iframe and restores its gate URL on return', () => {
    const lesson = mockLesson('youtube', ['youtube', 'rutube']);
    const youtubeGate = lesson.src('youtube');
    const rutubeGate = lesson.src('rutube');

    lesson.click('rutube');
    assert.equal(lesson.state.player, 'rutube');
    assert.equal(lesson.src('youtube'), 'about:blank');
    assert.equal(lesson.src('rutube'), rutubeGate);

    lesson.click('youtube');
    assert.equal(lesson.state.player, 'youtube');
    assert.equal(lesson.src('youtube'), youtubeGate);
    assert.equal(lesson.src('rutube'), 'about:blank');
});

test('the VK source stops on switching, and reselecting the same provider does not reload it', () => {
    const lesson = mockLesson('vk', ['vk', 'youtube']);
    const vkGate = lesson.src('vk');

    lesson.click('vk');
    assert.deepEqual(lesson.changes, []);
    lesson.click('youtube');
    assert.equal(lesson.src('vk'), 'about:blank');
    lesson.click('vk');
    assert.equal(lesson.src('vk'), vkGate);
    assert.equal(lesson.src('youtube'), 'about:blank');
});
