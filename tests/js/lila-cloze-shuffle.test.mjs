import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../public/lila/cloze/engine.js', import.meta.url), 'utf8');
const options = ['गच्छति', 'तिष्ठति', 'लसति'];

class Node extends EventTarget {
  children = [];
  attributes = new Map();
  classes = new Set();
  classList = {
    add: (...names) => names.forEach((name) => this.classes.add(name)),
    remove: (...names) => names.forEach((name) => this.classes.delete(name)),
    contains: (name) => this.classes.has(name),
    toggle: (name, on = !this.classes.has(name)) => {
      if (on) this.classes.add(name);
      else this.classes.delete(name);
      return on;
    },
  };
  constructor(tag) {
    super();
    this.tag = tag;
  }
  appendChild(child) { this.children.push(child); }
  setAttribute(name, value) { this.attributes.set(name, value); }
  removeAttribute(name) { this.attributes.delete(name); }
}

test('cloze grades the same word across all six display orders', () => {
  const observed = new Set();
  // Exercise every pair of Fisher–Yates choices for three distinct options.
  for (let first = 0; first < 3; first++) {
    for (let second = 0; second < 2; second++) {
      const randoms = [(first + 0.5) / 3, (second + 0.5) / 2];
      const math = Object.create(Math);
      math.random = () => {
        assert.ok(randoms.length, 'unexpected extra draw while shuffling');
        return randoms.shift();
      };
      const window = {};
      const container = new Node('main');
      runInNewContext(source, {
        Math: math, setInterval: () => 1, window,
        document: { createElement: (tag) => new Node(tag) },
      });

      const game = window.ClozeExercise.mount(container, {
        segments: [{ options, answer: 0 }],
        shuffle: true,
      });
      const passage = container.children.find((child) => child.className === 'passage');
      const [blank] = passage.children;
      const select = blank.children.find((child) => child.tag === 'select');
      const visibleOptions = select.children.slice(1).map((child) => child.value);
      assert.deepEqual([...visibleOptions].sort(), [...options].sort());
      observed.add(visibleOptions.join('|'));

      for (const value of visibleOptions) {
        select.value = value;
        select.dispatchEvent(new Event('change'));
        game.check();
        assert.equal(blank.classList.contains('correct'), value === 'गच्छति', visibleOptions.join(', '));
        assert.equal(blank.classList.contains('wrong'), value !== 'गच्छति', visibleOptions.join(', '));
      }
      assert.equal(randoms.length, 0);
      assert.deepEqual(options, ['गच्छति', 'तिष्ठति', 'लसति']);
    }
  }
  assert.equal(observed.size, 6);
});
