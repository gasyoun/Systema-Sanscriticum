import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const app = readFileSync(new URL('../../public/interactive/devanagari-de7107/app.js', import.meta.url), 'utf8');
const dataSource = readFileSync(new URL('../../public/interactive/devanagari-de7107/data.js', import.meta.url), 'utf8');
const { MODULES, BUILD_WORDS } = new Function(dataSource + '; return {MODULES, BUILD_WORDS};')();
const begin = app.indexOf('function exBuild(');
const end = app.indexOf('/* --- порядок варнамалы', begin);
assert.ok(begin >= 0 && end > begin);
const source = app.slice(begin, end);

class Element {
    constructor(tag, cls, html) {
        this.tagName = tag;
        this.className = cls || '';
        this.html = html || '';
        this.children = [];
        this.dataset = {};
        this.textContent = html || '';
        this.classes = new Set(this.className.split(' '));
        this.classList = {
            contains: (name) => this.classes.has(name),
            add: (name) => this.classes.add(name),
            remove: (name) => this.classes.delete(name),
        };
    }

    appendChild(child) {
        this.children.push(child);
        child.parent = this;
    }

    insertBefore(child, reference) {
        this.children.splice(this.children.indexOf(reference), 0, child);
        child.parent = this;
    }

    remove() {
        this.parent.children.splice(this.parent.children.indexOf(this), 1);
    }

    set innerHTML(value) { this.html = value; this.children = []; }
    get innerHTML() { return this.html; }
}

function mount(block) {
    const zone = new Element('div');
    const scores = [];
    const run = new Function('BUILD_WORDS', 'shuffle', 'el', 'esc', 'speakAvailable', 'saveScore',
        source + '; return exBuild;')(
        BUILD_WORDS, (items) => items.slice(), (...args) => new Element(...args),
        String, () => false, (id, percent) => scores.push(percent),
    );
    run(zone, block, 'synthetic');
    const find = (cls) => zone.children.find((child) => child.className === cls);
    const rows = () => zone.children.filter((child) => child.className === 'btnrow');
    return {
        zone, scores,
        fill(parts) {
            for (const part of parts) {
                const tile = find('build-pool').children.find((child) =>
                    child.dataset.p === part && !child.classList.contains('used'));
                assert.ok(tile, 'available tile: ' + part);
                tile.onclick();
            }
        },
        clear() {
            for (const slot of find('build-slots').children) slot.onclick();
        },
        selected() {
            return find('build-slots').children.map((slot) => slot.textContent);
        },
        actions: () => rows().length,
        next: () => rows().at(-1).children.at(-1).onclick(),
    };
}

for (const moduleId of [5, 7]) {
    const block = MODULES.find((module) => module.id === moduleId).blocks.find((block) => block.kind === 'build');
    test('module ' + moduleId + ': a solved word can count only once', () => {
        const exercise = mount(block);
        const first = BUILD_WORDS[block.words[0]].parts;
        exercise.fill(first);
        exercise.clear();
        // Locked solved slots keep their content. This prevents a second correct check.
        assert.deepEqual(exercise.selected(), first);
        assert.equal(exercise.actions(), 1);
        exercise.next();
        for (const word of block.words.slice(1)) {
            exercise.fill(BUILD_WORDS[word].parts);
            exercise.next();
        }
        assert.match(exercise.zone.innerHTML, new RegExp(block.words.length + ' / ' + block.words.length));
        assert.deepEqual(exercise.scores, [100]);
    });
    test('module ' + moduleId + ': wrong answer remains editable and has only one result row', () => {
        const exercise = mount(block);
        const first = BUILD_WORDS[block.words[0]].parts;
        exercise.fill(first.slice().reverse());
        assert.equal(exercise.actions(), 1);
        exercise.clear();
        assert.equal(exercise.actions(), 0);
        exercise.fill(first);
        assert.equal(exercise.actions(), 1);
        exercise.next();
        for (const word of block.words.slice(1)) {
            exercise.fill(BUILD_WORDS[word].parts);
            exercise.next();
        }
        assert.deepEqual(exercise.scores, [100]);
    });
}
