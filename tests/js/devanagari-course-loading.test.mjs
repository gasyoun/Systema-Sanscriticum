import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const base = '../../public/interactive/devanagari-de7107/';
const page = readFileSync(new URL(base + 'index.html', import.meta.url), 'utf8');
const app = readFileSync(new URL(base + 'app.js', import.meta.url), 'utf8');
const data = readFileSync(new URL(base + 'data.js', import.meta.url), 'utf8');
const modules = new Function(data + '; return MODULES;')();
const mainMarkup = page.match(/<main id="main">([\s\S]*?)<\/main>/)[1];
const activeMarkup = mainMarkup.replace(/<noscript>[\s\S]*?<\/noscript>/g, '');
const inline = [...page.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)?.[1];

function fixture() {
    let removed = false;
    let onReady;
    let reloads = 0;
    const status = { textContent: 'Если курс не открылся, обновите страницу.' };
    const retry = {
        hidden: true,
        addEventListener(type, handler) {
            assert.equal(type, 'click');
            this.click = handler;
        },
    };
    const main = {
        children: [],
        appendChild(node) { this.children.push(node); },
        set innerHTML(_) { removed = true; this.children = []; },
    };
    const crumbs = {};
    const document = {
        getElementById(id) {
            if (removed) return null;
            return { 'course-load-status': status, 'course-load-retry': retry }[id] ?? null;
        },
        addEventListener(type, handler) {
            assert.equal(type, 'DOMContentLoaded');
            onReady = handler;
        },
    };
    if (inline) new Function('document', 'window', inline)(
        document, { location: { reload() { reloads++; } } },
    );
    const start = app.indexOf('function renderHome()');
    const end = app.indexOf('/* ---------- блоки урока ---------- */', start);
    assert.ok(start >= 0 && end > start);
    const el = (tag, cls, html) => ({
        tag, cls, html, children: [],
        appendChild(node) { this.children.push(node); },
    });
    // Exact current renderer only: no loadState, SCORM, routing or real student data.
    const renders = new Function('main', '$', 'el', 'MODULES', 'moduleDone', 'progressPercent',
        'state', 'esc', 'renderBlock', app.slice(start, end) + '; return {renderHome,renderModule};')(
        main, () => crumbs, el, modules, () => false, () => 0, { final: null }, String, () => {},
    );
    return {
        status, retry, main, crumbs, renders,
        ready() { onReady?.(); },
        removed: () => removed,
        reloads: () => reloads,
    };
}

test('dependency load failure leaves an actionable fallback and text guide with JavaScript enabled', () => {
    assert.match(activeMarkup, /<h1>Деванагари с нуля<\/h1>/);
    assert.match(activeMarkup, /id="course-load-status"[^>]*role="status"/);
    assert.match(activeMarkup, /<button[^>]*id="course-load-retry"[^>]*hidden/);
    assert.match(activeMarkup, /href="https:\/\/samskrtam\.ru\/faq\/learn\/devanagari\/"/);
    assert.match(mainMarkup, /<noscript>[\s\S]*?Включите JavaScript[\s\S]*?<\/noscript>/);
    assert.ok(page.indexOf('<script src="app.js"></script>') < page.indexOf('document.addEventListener("DOMContentLoaded"'));
    const f = fixture();
    // With no successful app render (e.g. data.js or app.js fails), fallback survives.
    f.ready();
    assert.equal(f.removed(), false);
    assert.equal(f.status.textContent, 'Не удалось загрузить курс. Попробуйте ещё раз.');
    assert.equal(f.retry.hidden, false);
    assert.equal(f.reloads(), 0);
    f.retry.click();
    assert.equal(f.reloads(), 1);
});

test('healthy home and deep-linked module remove the fallback before the ready check', () => {
    for (const route of ['home', 'module']) {
        const f = fixture();
        if (route === 'home') f.renders.renderHome();
        else f.renders.renderModule(5);
        assert.equal(f.removed(), true);
        assert.equal(f.main.children[0].tag, 'h2');
        assert.equal(f.main.children[0].html, route === 'home' ? 'Деванагари с нуля' : '5. Лигатуры (самйога)');
        f.ready();
        assert.equal(f.retry.hidden, true);
        assert.equal(f.reloads(), 0);
    }
});
