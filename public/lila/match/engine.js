/* ============================================================
   Match-the-pairs exercise engine.
   Renders a two-column "connect each item on the left to its
   partner on the right" drill from a plain config object.
   Sibling to sort/engine.js — same theme, a11y, offline, no deps.

   Usage:
     MatchExercise.mount(containerEl, config);
   where config = {
     task:      "Найдите для каждого корня форму 3 л. ед. ч.", // optional instruction line
     feedback:  "Задание решено верно.",                       // shown when all pairs correct
     leftTitle: "Формы",   // optional column headings
     rightTitle:"Корни",
     perRound:  8,          // optional: sample N pairs per round (omit = all)
     shuffle:   true,        // optional (default true)
     pairs: [
       { left:{text:"गच्छति", hint:"идёт"}, right:{text:"gam-"} },  // hint optional either side
       ...   // 2+ pairs
     ]
   }
    Correct pairing is positional by default: pairs[i].left ↔ pairs[i].right.
    Packs with indistinguishable left labels can opt in via acceptIdenticalLeftText.

    H4692 — difficulty telemetry: the engine times the round and, when it
    completes, exposes window.SGX_ROUND_RESULT = {hints, items:[{l, r, ms,
    wrong}]} — ms from round build to each pair's first link, wrong = how many
    «Проверить» presses scored that pair wrong. telemetry.js forwards it as
    one `item_result` event (same opt-in pattern as SGX_SEEN_ITEMS).
    ============================================================ */
(function (global) {
  "use strict";

  function el(tag, cls, html) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (html != null) e.innerHTML = html;
    return e;
  }
  function esc(s) {
    return String(s == null ? "" : s)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }
  function shuffleArr(a) {
    a = a.slice();
    for (var i = a.length - 1; i > 0; i--) {
      var j = Math.floor(Math.random() * (i + 1));
      var t = a[i]; a[i] = a[j]; a[j] = t;
    }
    return a;
  }

  // Well-spread hues for up to a dozen simultaneous links; readable on
  // both light and dark grounds at the fixed sat/lightness below.
  var HUES = [16, 145, 262, 45, 200, 328, 96, 238, 4, 174, 300, 68];
  function hueVal(i) { return (i < HUES.length) ? HUES[i] : (i * 47) % 360; }

  function mount(container, cfg) {
    cfg = cfg || {};
    var allPairs = (cfg.pairs || []).filter(function (p) {
      return p && p.left && p.right && p.left.text != null && p.right.text != null;
    });
    if (allPairs.length < 2) {
      container.innerHTML = '<p style="color:#b23b2e;font-family:sans-serif">' +
        'Нужны минимум две пары, у каждой левый и правый элемент.</p>';
      return null;
    }
    var doShuffle = cfg.shuffle !== false;
    var perRound = (typeof cfg.perRound === "number" && cfg.perRound > 0) ? cfg.perRound : 0;

    container.classList.add("matchx");
    container.innerHTML = "";

    if (cfg.task) container.appendChild(el("p", "task", esc(cfg.task)));

    // ---- toolbar ----
    var toolbar = el("div", "toolbar");
    var hintBtn  = el("button", "ghost", "Показать подсказки");
    hintBtn.setAttribute("aria-pressed", "false");
    var checkBtn = el("button", "primary", "Проверить");
    var resetBtn = el("button", "ghost", "Заново");
    var spacer   = el("span", "spacer");
    // H4840 — visible round stopwatch (MG 14-09-2026): runs from build(),
    // freezes when the round is solved, restarts with «Заново».
    var timerEl  = el("span", "timer", "0:00");
    timerEl.setAttribute("role", "timer");
    timerEl.setAttribute("aria-label", "Время раунда");
    var score    = el("span", "score");
    score.setAttribute("role", "status");
    var hasHints = allPairs.some(function (p) {
      return (p.left && p.left.hint) || (p.right && p.right.hint);
    });
    if (hasHints) toolbar.appendChild(hintBtn);
    toolbar.appendChild(checkBtn);
    toolbar.appendChild(resetBtn);
    toolbar.appendChild(spacer);
    toolbar.appendChild(timerEl);
    toolbar.appendChild(score);
    container.appendChild(toolbar);

    // ---- board: two columns ----
    var board = el("div", "board");
    function makeColumn(side, title) {
      var col = el("section", "col side-" + side);
      col.appendChild(el("p", "col-title", esc(title)));
      var drop = el("div", "col-drop");
      drop.dataset.side = side;
      col.appendChild(drop);
      board.appendChild(col);
      return drop;
    }
    var dropL = makeColumn("l", cfg.leftTitle || "Слева");
    var dropR = makeColumn("r", cfg.rightTitle || "Справа");
    container.appendChild(board);

    // ---- feedback ----
    var feedback = el("div", "feedback",
      '<span class="om">🕉</span><span>' +
      esc(cfg.feedback || "Задание решено верно.") + '</span>');
    container.appendChild(feedback);

    // ---- state ----
    var selected = null;       // currently selected card element (either column)
    var dragged = null;
    var usedHues = {};         // hue-slot index -> true
    var linkCtr = 0;
    var totalPairs = 0;

    // H4692 — per-pair difficulty stats, reset by build(): pid -> {ms, wrong},
    // where ms is time from round build to the pair's first link.
    var roundStart = 0;
    var itemStats = {};

    function now() {
      return (typeof performance !== "undefined" && performance.now)
        ? performance.now() : Date.now();
    }

    // H4840 — visible stopwatch state (separate from the ms telemetry above).
    var timerStart = 0;
    var timerFrozen = false;
    var timerHandle = null;

    function timerText(ms) {
      var s = Math.max(0, Math.floor(ms / 1000));
      return Math.floor(s / 60) + ":" + ("0" + (s % 60)).slice(-2);
    }
    function timerReset() {
      timerFrozen = false;
      timerStart = now();
      timerEl.textContent = "0:00";
      if (!timerHandle) {
        timerHandle = setInterval(function () {
          if (!timerFrozen) timerEl.textContent = timerText(now() - timerStart);
        }, 500);
      }
    }
    function timerStop() {
      timerFrozen = true;
      timerEl.textContent = timerText(now() - timerStart);
    }

    function nextHueSlot() {
      var i;
      for (i = 0; i < HUES.length; i++) { if (!usedHues[i]) { usedHues[i] = true; return i; } }
      // beyond the palette: keep handing out fresh indices
      for (i = HUES.length; ; i++) { if (!usedHues[i]) { usedHues[i] = true; return i; } }
    }

    function clearSelection() {
      if (selected) {
        selected.classList.remove("selected");
        selected.setAttribute("aria-pressed", "false");
      }
      selected = null;
    }
    function selectCard(card) {
      if (selected === card) { clearSelection(); return; }
      clearSelection();
      selected = card;
      card.classList.add("selected");
      card.setAttribute("aria-pressed", "true");
    }
    function updateCardName(card) {
      var label = card.dataset.baseLabel;
      if (card.dataset.hintLabel && container.classList.contains("show-hints")) label += " — " + card.dataset.hintLabel;
      if (card.dataset.hueSlot != null) label += " — связь " + (Number(card.dataset.hueSlot) + 1);
      if (card.classList.contains("correct")) label += " — верно";
      if (card.classList.contains("wrong")) label += " — неверно";
      card.setAttribute("aria-label", label);
    }
    function clearMark(card) {
      card.classList.remove("correct", "wrong");
      card.querySelector(".mark").textContent = "";
      updateCardName(card);
    }
    function clearAllMarks() {
      Array.prototype.forEach.call(board.querySelectorAll(".card"), clearMark);
    }

    function link(a, b) {
      // a and b are unlinked cards on opposite columns
      var id = ++linkCtr;
      // H4692 — first time this pair gets connected: stamp the elapsed ms.
      var pid = a.dataset.pid;
      if (!itemStats[pid]) {
        itemStats[pid] = { ms: Math.max(0, Math.round(now() - roundStart)), wrong: 0 };
      }
      var slot = nextHueSlot();
      var h = hueVal(slot);
      [a, b].forEach(function (c) {
        c.dataset.linkId = String(id);
        c.dataset.hueSlot = String(slot);
        c.style.setProperty("--link", "hsl(" + h + " 58% 47%)");
        c.classList.add("linked");
        c.querySelector(".badge").textContent = String(slot + 1);
      });
      clearSelection();
      updateScore();
    }
    function unlink(card) {
      var id = card.dataset.linkId;
      if (!id) return;
      var slot = card.dataset.hueSlot;
      if (slot != null) delete usedHues[slot];
      Array.prototype.forEach.call(board.querySelectorAll('[data-link-id="' + id + '"]'), function (c) {
        c.classList.remove("linked", "correct", "wrong");
        c.style.removeProperty("--link");
        delete c.dataset.linkId;
        delete c.dataset.hueSlot;
        c.querySelector(".badge").textContent = "";
        c.querySelector(".mark").textContent = "";
      });
      updateScore();
    }

    function activate(card) {
      // primary interaction: click / Enter / Space on a card
      if (card.dataset.linkId) { unlink(card); clearSelection(); return; }
      if (!selected) { selectCard(card); return; }
      if (selected === card) { clearSelection(); return; }
      if (selected.dataset.side === card.dataset.side) { selectCard(card); return; }
      // opposite columns, both unlinked → connect
      link(selected, card);
    }

    function makeCard(item, pid, side) {
      var c = el("div", "card");
      c.setAttribute("draggable", "true");
      c.setAttribute("tabindex", "0");
      c.setAttribute("role", "button");
      c.dataset.pid = String(pid);
      c.dataset.side = side;
      c.dataset.baseLabel = item.text || "";
      c.dataset.hintLabel = item.hint || "";
      updateCardName(c);
      c.setAttribute("aria-pressed", "false");
      var html = '<span class="badge" aria-hidden="true"></span>';
      html += '<span class="word">' + esc(item.text) + '</span>';
      if (item.hint) html += '<span class="hint">' + esc(item.hint) + '</span>';
      html += '<span class="mark" aria-hidden="true"></span>';
      c.innerHTML = html;
      c.addEventListener("click", function (ev) { ev.stopPropagation(); activate(c); });
      c.addEventListener("keydown", function (e) {
        if (e.key === "Enter" || e.key === " ") { e.preventDefault(); activate(c); }
      });
      c.addEventListener("dragstart", function (e) {
        c.classList.add("dragging");
        e.dataTransfer.setData("text/plain", "");
        e.dataTransfer.effectAllowed = "move";
        dragged = c;
      });
      c.addEventListener("dragend", function () { c.classList.remove("dragging"); dragged = null; });
      c.addEventListener("dragover", function (e) {
        if (dragged && dragged.dataset.side !== c.dataset.side) {
          e.preventDefault(); e.dataTransfer.dropEffect = "move"; c.classList.add("over");
        }
      });
      c.addEventListener("dragleave", function () { c.classList.remove("over"); });
      c.addEventListener("drop", function (e) {
        e.preventDefault(); c.classList.remove("over");
        if (!dragged || dragged === c) return;
        if (dragged.dataset.side === c.dataset.side) return;
        // re-link: drop onto/ from a linked card replaces the old connection(s)
        if (dragged.dataset.linkId) unlink(dragged);
        if (c.dataset.linkId) unlink(c);
        link(dragged, c);
      });
      return c;
    }

    function linkedCount() {
      return board.querySelectorAll('.side-l .card.linked').length;
    }
    function updateScore() {
      score.textContent = "Соединено " + linkedCount() + " / " + totalPairs;
      feedback.classList.remove("show");
      clearAllMarks();
    }

    function check() {
      var leftCards = board.querySelectorAll('.side-l .card');
      var leftTextById = cfg.acceptIdenticalLeftText === true ? Object.create(null) : null;
      if (leftTextById) {
        Array.prototype.forEach.call(leftCards, function (lc) {
          leftTextById[lc.dataset.pid] = lc.querySelector(".word").textContent;
        });
      }
      var allLinked = true, correct = 0;
      Array.prototype.forEach.call(leftCards, function (lc) {
        clearMark(lc);
        var id = lc.dataset.linkId;
        if (!id) { allLinked = false; return; }
        var partner = board.querySelector('.side-r .card[data-link-id="' + id + '"]');
        var ok = partner && (partner.dataset.pid === lc.dataset.pid ||
          (leftTextById && leftTextById[lc.dataset.pid] === leftTextById[partner.dataset.pid]));
        [lc, partner].forEach(function (c) {
          if (!c) return;
          clearMark(c);
          c.classList.add(ok ? "correct" : "wrong");
          c.querySelector(".mark").textContent = ok ? "✓" : "✕";
          updateCardName(c);
        });
        // H4692 — a check press that scored this pair wrong is a difficulty signal.
        if (!ok && itemStats[lc.dataset.pid]) itemStats[lc.dataset.pid].wrong++;
        if (ok) correct++;
      });
      score.textContent = "Верно " + correct + " / " + totalPairs;
      var solved = allLinked && correct === totalPairs;
      feedback.classList.toggle("show", solved);
      if (solved) {
        timerStop();                    // H4840
        exposeRoundResult(leftCards);
      }
    }

    // H4692 — on a solved round, expose {hints, items:[{l, r, ms, wrong}]} at
    // window.SGX_ROUND_RESULT for telemetry.js (sent with the `complete`
    // signal it already watches). Texts are curriculum content, no PII.
    function exposeRoundResult(leftCards) {
      var items = [];
      Array.prototype.forEach.call(leftCards, function (lc) {
        var partner = board.querySelector(
          '.side-r .card[data-link-id="' + lc.dataset.linkId + '"]');
        if (!partner) return;
        var st = itemStats[lc.dataset.pid] || {};
        var lw = lc.querySelector(".word");
        var rw = partner.querySelector(".word");
        items.push({
          l: lw ? lw.textContent : "",
          r: rw ? rw.textContent : "",
          ms: (typeof st.ms === "number") ? st.ms : 0,
          wrong: st.wrong || 0
        });
      });
      window.SGX_ROUND_RESULT = {
        hints: container.classList.contains("show-hints") ? 1 : 0,
        items: items
      };
    }

    function build() {
      clearSelection();
      dragged = null;
      feedback.classList.remove("show");
      usedHues = {}; linkCtr = 0;
      roundStart = now();   // H4692 — fresh timer per round
      itemStats = {};
      timerReset();         // H4840
      dropL.innerHTML = ""; dropR.innerHTML = "";

      var pairs = allPairs;
      if (perRound && perRound < allPairs.length) {
        pairs = shuffleArr(allPairs).slice(0, perRound);
      }
      totalPairs = pairs.length;

      var lefts  = pairs.map(function (p, i) { return { item: p.left,  pid: i }; });
      var rights = pairs.map(function (p, i) { return { item: p.right, pid: i }; });
      (doShuffle ? shuffleArr(lefts)  : lefts ).forEach(function (d) { dropL.appendChild(makeCard(d.item, d.pid, "l")); });
      (doShuffle ? shuffleArr(rights) : rights).forEach(function (d) { dropR.appendChild(makeCard(d.item, d.pid, "r")); });
      updateScore();
    }

    board.addEventListener("keydown", function (e) {
      if (e.key !== "Escape" || !selected || !e.target.closest(".card")) return;
      e.preventDefault();
      var card = selected;
      clearSelection();
      card.focus();
    });

    // clicking empty column space clears the current selection
    board.addEventListener("click", function (e) {
      if (!e.target.closest(".card")) clearSelection();
    });

    hintBtn.addEventListener("click", function () {
      var on = container.classList.toggle("show-hints");
      hintBtn.setAttribute("aria-pressed", String(on));
      hintBtn.textContent = on ? "Скрыть подсказки" : "Показать подсказки";
      Array.prototype.forEach.call(board.querySelectorAll(".card"), updateCardName);
    });
    checkBtn.addEventListener("click", check);
    resetBtn.addEventListener("click", build);

    build();
    return { check: check, reset: build, element: container };
  }

  global.MatchExercise = { mount: mount };
})(window);
