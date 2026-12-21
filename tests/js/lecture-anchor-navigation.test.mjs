import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import vm from 'node:vm';

const root = new URL('../../', import.meta.url);

const documents = [
    'lecture-ui/templates/template.html.j2',
    'public/lectures/sakralnaia-geografiia-indii-1-040326/index.html',
    'public/lectures/sakralnaia-geografiia-indii-1-040326-2/index.html',
];

function clickHandler(path) {
    const html = readFileSync(new URL(path, root), 'utf8');
    const end = html.indexOf("  window.addEventListener('popstate', function(e) {");
    const start = html.lastIndexOf("  document.addEventListener('click', function(e) {", end);
    assert.ok(start >= 0 && end > start);

    const effects = [];
    const slide = { id: 'slide-1' };
    let click;
    vm.runInNewContext(html.slice(start, end), {
        document: {
            addEventListener(type, handler) {
                assert.equal(type, 'click');
                click = handler;
            },
            getElementById(id) {
                assert.equal(id, slide.id);
                return slide;
            },
        },
        history: {
            replaceState(state, title, url) {
                effects.push(['replace', state.scrollTop, url]);
            },
            pushState(state, title, url) {
                effects.push(['push', state.prevScrollTop, url]);
            },
        },
        location: { hash: '', href: '/lecture/' },
        getScrollTop: () => 160,
        scrollPanelToEl: el => effects.push(['scroll', el.id]),
    });

    return {
        run(options = {}) {
            click({
                button: 0,
                target: { closest: () => ({ getAttribute: () => '#slide-1' }) },
                preventDefault: () => effects.push(['prevent']),
                ...options,
            });
            return effects;
        },
    };
}

for (const path of documents) {
    test(path + ' preserves ordinary click navigation', () => {
        assert.deepEqual(clickHandler(path).run(), [
            ['prevent'],
            ['replace', 160, '/lecture/'],
            ['push', 160, '#slide-1'],
            ['scroll', 'slide-1'],
        ]);
    });

    test(path + ' leaves native modified and already handled clicks alone', () => {
        for (const options of [
            { ctrlKey: true },
            { metaKey: true },
            { shiftKey: true },
            { altKey: true },
            { button: 1 },
            { defaultPrevented: true },
        ]) {
            assert.deepEqual(clickHandler(path).run(options), [], JSON.stringify(options));
        }
    });
}
