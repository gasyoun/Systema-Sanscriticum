/* node --test tests/test_lila_sort_keyboard.cjs (no browser dependency).
   The DOM stub tests engine behavior and native button contracts, not the
   browser's own keyboard-event synthesis or tab order. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {test} = require('node:test');
const vm = require('node:vm');

function fixture() {
  const document = { activeElement: null, createElement: tag => new Element(tag) };
  class Element {
    constructor(tag) {
      this.tagName = tag.toUpperCase();
      this.className = '';
      this.children = [];
      this.attrs = {};
      this.listeners = {};
      this.dataset = new Proxy({}, { set: (obj, k, v) => { obj[k] = String(v); return true; } });
      this.style = { setProperty() {} };
      const names = () => this.className.split(/\s+/).filter(Boolean);
      this.classList = {
        contains: c => names().includes(c),
        add: c => { this.className = [...new Set([...names(), c])].join(' '); },
        remove: (...cs) => { this.className = names().filter(n => !cs.includes(n)).join(' '); },
        toggle: (c, on = !names().includes(c)) => {
          if (on) this.classList.add(c);
          else this.classList.remove(c);
          return on;
        },
      };
    }
    set innerHTML(html) {
      this.children = [];
      this.textContent = html;
      const word = html.match(/<span class="word">(.*?)<\/span>/);
      if (word) {
        const span = this.appendChild(new Element('span'));
        span.className = 'word';
        span.textContent = word[1];
        this.appendChild(new Element('span')).className = 'mark';
      }
    }
    appendChild(el) {
      if (el.parentElement) {
        el.parentElement.children = el.parentElement.children.filter(c => c !== el);
      }
      this.children.push(el);
      el.parentElement = this;
      return el;
    }
    focus() { document.activeElement = this; }
    setAttribute(k, v) { this.attrs[k] = v; }
    addEventListener(type, handler) { this.listeners[type] = handler; }
    dispatch(type, data = {}) {
      const event = {
        target: this, preventDefault() { this.prevented = true; },
        stopPropagation() { this.stopped = true; }, ...data,
      };
      for (let el = this; el && !event.stopped; el = el.parentElement) {
        el.listeners[type]?.(event);
      }
      return event;
    }
    closest(cls) {
      if (this.classList.contains(cls.slice(1))) return this;
      return this.parentElement?.closest(cls) ?? null;
    }
    querySelectorAll(cls) {
      return this.children.flatMap(c => [
        ...(c.classList.contains(cls.slice(1)) ? [c] : []),
        ...c.querySelectorAll(cls),
      ]);
    }
    querySelector(cls) { return this.querySelectorAll(cls)[0] ?? null; }
  }
  const root = new Element('div');
  const engine = process.env.LILA_SORT_TEST_ENGINE ??
    path.join(__dirname, '../public/lila/sort/engine.js');
  const window = {};
  vm.runInNewContext(fs.readFileSync(engine, 'utf8'), {
    document, window, setInterval: () => 1,
  });
  window.SortExercise.mount(root, {
    shuffle: false,
    groups: ['Мужской', 'Женский', 'Средний'].map((label, i) => ({
      label, items: [{ text: ['अजः', 'लता', 'वनम्'][i] }],
    })),
  });
  const buckets = root.querySelectorAll('.bucket');
  const [tray] = root.querySelectorAll('.tray');
  const [check] = root.querySelectorAll('.primary');
  return { root, document, buckets, tray, check };
}

test('native destinations let the engine sort three cards and check the key', () => {
  const {root, document, buckets, tray, check} = fixture();
  const destination = buckets.map(b => b.querySelector('.destination'));
  assert.deepEqual(destination.map(b => b?.tagName), ['BUTTON', 'BUTTON', 'BUTTON']);
  const cards = tray.querySelectorAll('.card');
  cards[0].focus();
  const pick = (card, key) => {
    assert.equal(document.activeElement, card);
    assert.equal(card.attrs.tabindex, '0');
    assert.equal(card.dispatch('keydown', {key}).prevented, true);
    assert.equal(card.attrs['aria-pressed'], 'true');
    assert.equal(document.activeElement, destination[0]);
  };
  const place = (btn, card, zone) => {
    assert.equal(btn.type, 'button');
    btn.focus(); // Stand-in for arriving at that native button with Tab.
    btn.dispatch('click', {detail: 0}); // Native Enter/Space emits this click.
    assert.equal(card.parentElement, zone);
    assert.equal(card.attrs['aria-pressed'], 'false');
  };
  pick(cards[0], 'Enter');
  assert.equal(destination[0].attrs['aria-label'], 'Поместить в группу: Мужской');
  place(destination[0], cards[0], buckets[0].querySelector('.drop'));
  pick(cards[1], ' ');
  place(destination[2], cards[1], buckets[2].querySelector('.drop'));
  pick(cards[2], 'Enter');
  place(destination[2], cards[2], buckets[2].querySelector('.drop'));
  assert.equal(document.activeElement, check);
  assert.equal(root.querySelector('.score').textContent, 'Размещено 3 / 3');
  check.dispatch('click', {detail: 0});
  assert.equal(root.querySelector('.score').textContent, 'Верно 2 / 3');
  assert.equal(cards[1].classList.contains('wrong'), true);

  cards[1].focus();
  pick(cards[1], ' ');
  place(tray.querySelector('.destination'), cards[1], tray.querySelector('.drop'));
  pick(cards[1], 'Enter');
  place(destination[1], cards[1], buckets[1].querySelector('.drop'));
  check.dispatch('click', {detail: 0});
  assert.equal(root.querySelector('.score').textContent, 'Верно 3 / 3');
  assert.equal(root.querySelector('.feedback').classList.contains('show'), true);
});

test('the same engine still accepts tap-to-place and drag-to-drop', () => {
  const {root, buckets, tray} = fixture();
  const [tap, drag] = tray.querySelectorAll('.card');
  tap.dispatch('click', {detail: 1});
  buckets[0].dispatch('click', {detail: 1});
  assert.equal(tap.parentElement, buckets[0].querySelector('.drop'));

  const drop = buckets[1].querySelector('.drop');
  const dataTransfer = {setData() {}};
  drag.dispatch('dragstart', {dataTransfer});
  drop.dispatch('dragover', {dataTransfer});
  assert.equal(buckets[1].classList.contains('over'), true);
  drop.dispatch('drop', {dataTransfer});
  drag.dispatch('dragend', {dataTransfer});
  assert.equal(drag.parentElement, drop);
  assert.equal(buckets[1].classList.contains('over'), false);
  assert.equal(root.querySelector('.score').textContent, 'Размещено 2 / 3');
});
