import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/shop/testimonials-library.blade.php', import.meta.url), 'utf8');
const script = blade.match(/<script>([\s\S]*?)<\/script>/)[1];

function fixture(width, count, reduced = false, media) {
    class Element {
        constructor() {
            this.children = [];
            this.styles = {};
            this.style = { setProperty: (key, value) => { this.styles[key] = value; } };
            this.attrs = {};
            this.classes = new Set();
            this.classList = {
                add: (value) => this.classes.add(value),
                contains: (value) => this.classes.has(value),
                remove: (value) => this.classes.delete(value),
                toggle: (value) => {
                    if (this.classes.delete(value)) return false;
                    this.classes.add(value);
                    return true;
                },
            };
            this.listeners = {};
            this.hidden = true;
        }
        set innerHTML(value) { assert.equal(value, ''); this.children = []; }
        appendChild(el) { this.children.push(el); }
        setAttribute(key, value) { this.attrs[key] = value; }
        addEventListener(event, callback) { this.listeners[event] = callback; }
        querySelectorAll(selector) {
            const matches = [];
            for (const child of this.children) {
                if (selector === '.' + child.className) matches.push(child);
                matches.push(...child.querySelectorAll(selector));
            }
            return matches;
        }
        querySelector(selector) { return this.querySelectorAll(selector)[0]; }
        cloneNode() { return new Element(); }
        get offsetHeight() { return this.children.length * 100; }
    }

    const stage = new Element();
    stage.clientWidth = width;
    const source = new Element();
    const box = new Element();
    const controls = new Element();
    const toggle = new Element();
    controls.querySelector = () => toggle;
    stage.parentElement = { querySelector: () => controls };
    stage.querySelector = selector => selector === '[data-glx-source]' ? source : box;
    for (let i = 0; i < count; i++) source.appendChild(new Element());
    const window = {
        matchMedia: () => ({ matches: reduced }),
        addEventListener(event, callback) { this[event] = callback; },
    };
    if (media) window.matchMedia = () => media;
    runInNewContext(script, {
        document: {
            getElementById: () => stage,
            createElement: () => new Element(),
        },
        window,
        setTimeout: callback => { callback(); return 1; },
        clearTimeout: () => {},
    });
    return {
        stage, source, box, controls, toggle,
        resize(value) { stage.clientWidth = value; window.resize?.(); },
        click() { toggle.listeners.click(); },
        widths() { return box.children.map(col => Number.parseInt(col.styles['--glx-col-w'])); },
    };
}

test('same-column resize updates widths without rebuilding or randomising the animation', () => {
    const f = fixture(1000, 2);
    assert.deepEqual(f.widths(), [500, 500]);
    const original = [...f.box.children];
    const delays = original.map(col => col.styles['--glx-delay']);
    const durations = original.map(col => col.styles['--glx-dur']);
    f.resize(600);
    assert.deepEqual(f.widths(), [300, 300]);
    assert.deepEqual(f.box.children, original);
    assert.deepEqual(f.box.children.map(col => col.styles['--glx-delay']), delays);
    assert.deepEqual(f.box.children.map(col => col.styles['--glx-dur']), durations);
    f.resize(1200);
    assert.deepEqual(f.widths(), [600, 600]);
    assert.deepEqual(f.box.children, original);
});

test('static mode resize is applied when animation resumes and column changes still rebuild', () => {
    const f = fixture(600, 6);
    assert.deepEqual(f.widths(), [300, 300]);
    f.click();
    assert.equal(f.stage.classList.contains('glx-live'), false);
    assert.equal(f.toggle.attrs['aria-pressed'], 'true');
    f.resize(800);
    assert.deepEqual(f.widths(), [300, 300]);
    f.click();
    assert.deepEqual(f.widths(), [266, 266, 266]);
    assert.equal(f.stage.classList.contains('glx-live'), true);
    assert.equal(f.toggle.attrs['aria-pressed'], 'false');
    f.click();
    f.resize(750);
    f.click();
    assert.deepEqual(f.widths(), [250, 250, 250]);
    assert.equal(f.source.children.length, 6);
});

test('single-column cap and reduced-motion source grid remain unchanged', () => {
    const f = fixture(400, 6);
    assert.deepEqual(f.widths(), [400]);
    f.resize(430);
    assert.deepEqual(f.widths(), [420]);
    f.resize(320);
    assert.deepEqual(f.widths(), [320]);
    const reduced = fixture(1000, 6, true);
    assert.equal(reduced.controls.hidden, true);
    assert.equal(reduced.stage.classList.contains('glx-live'), false);
    assert.equal(reduced.source.children.length, 6);
    assert.deepEqual(reduced.widths(), []);
});

test('a reduced-motion preference change stops moving reviews until animation is explicitly resumed', () => {
    const mediaQuery = Object.assign(new EventTarget(), { matches: false });
    const setReducedMotion = (matches) => {
        mediaQuery.matches = matches;
        mediaQuery.dispatchEvent(new Event('change'));
    };
    const f = fixture(600, 6, false, mediaQuery);
    assert.equal(f.stage.classList.contains('glx-live'), true);
    assert.deepEqual(f.widths(), [300, 300]);

    setReducedMotion(true);
    assert.equal(f.stage.classList.contains('glx-live'), false);
    assert.equal(f.toggle.attrs['aria-pressed'], 'true');
    assert.equal(f.toggle.attrs['aria-disabled'], 'true');
    f.click();
    assert.equal(f.stage.classList.contains('glx-live'), false);
    f.resize(800);

    setReducedMotion(false);
    assert.equal(f.stage.classList.contains('glx-live'), false);
    assert.equal(f.toggle.attrs['aria-pressed'], 'true');
    assert.equal(f.toggle.attrs['aria-disabled'], 'false');
    f.click();
    assert.equal(f.stage.classList.contains('glx-live'), true);
    assert.equal(f.toggle.attrs['aria-pressed'], 'false');
    assert.deepEqual(f.widths(), [266, 266, 266]);
    assert.equal(f.source.children.length, 6);
});
