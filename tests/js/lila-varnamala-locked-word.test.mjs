import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const dataSource = readFileSync(new URL('../../public/lila/varnamala/data.js', import.meta.url), 'utf8');
const engineSource = readFileSync(new URL('../../public/lila/varnamala/engine.js', import.meta.url), 'utf8');

class Element {
    constructor() {
        this.children = [];
        this.attributes = new Map();
        this.events = {};
        this.dataset = {};
        this.classes = new Set();
        this.classList = {
            add: (...names) => names.forEach((name) => this.classes.add(name)),
            remove: (...names) => names.forEach((name) => this.classes.delete(name)),
            toggle: (name, force = !this.classes.has(name)) => {
                if (force) this.classes.add(name);
                else this.classes.delete(name);
                return force;
            },
        };
    }

    appendChild(child) { this.children.push(child); }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    removeAttribute(name) { this.attributes.delete(name); }
    getAttribute(name) { return this.attributes.get(name) ?? null; }
    addEventListener(type, handler) { this.events[type] = handler; }
    querySelectorAll(selector) {
        return this.children.filter((child) => child.className === selector.slice(1));
    }
}

function runRegression(locale, assert, vmRun, dataSource, engineSource) {
    const roles = {};
    const root = new Element();
    root.querySelector = (selector) => {
        const name = selector.match(/"([^"]+)"/)[1];
        return roles[name] ??= new Element();
    };
    const window = {};
    const sandbox = { window, document: { createElement: () => new Element() }, setTimeout: () => 0 };
    vmRun(dataSource, sandbox);
    vmRun(engineSource, sandbox);
    const api = window.VarnamalaPilot.mount(root, { locale });
    const check = (stage, index = 0) => {
        assert.equal(api.getState().stage, stage);
        assert.equal(api.getState().idx, index);
        for (const role of ['card-word', 'card-meta', 'card-gloss']) {
            assert.equal(roles[role].getAttribute('aria-hidden'), stage < 3 ? 'true' : null,
                `${locale} stage ${stage} ${role}`);
        }
        // Instructions, pronunciation and controls remain accessible.
        for (const role of ['card-sound', 'card-ph', 'btn-poke', 'btn-say', 'btn-next']) {
            assert.notEqual(roles[role].getAttribute('aria-hidden'), 'true');
        }
        const item = window.VARNAMALA_PILOT.aksaras[index];
        assert.equal(roles['card-word'].textContent, item.word.devanagari);
        assert.equal(roles['card-gloss'].textContent, item.word[locale === 'en' ? 'translation_en' : 'translation_ru']);
    };
    check(0);
    for (let stage = 1; stage <= 3; stage++) {
        let prevented = false;
        roles.canvas.events.keydown({ key: stage === 2 ? ' ' : 'Enter', preventDefault() { prevented = true; } });
        assert.equal(prevented, true);
        check(stage);
    }
    // A fourth activation resets the same letter; a fresh unlock still works.
    roles.canvas.events.click();
    check(0);
    for (let stage = 1; stage <= 3; stage++) {
        roles['btn-poke'].events.click();
        check(stage);
    }
    roles['btn-next'].events.click();
    check(0, 1);
    // Returning via the chip strip also resets the stage.
    roles.strip.children[0].events.click();
    check(0);
}

for (const locale of ['ru', 'en']) {
    test(`Varnamala keeps locked word out of accessibility tree (${locale})`, () => {
        runRegression(locale, assert, runInNewContext, dataSource, engineSource);
    });
}
