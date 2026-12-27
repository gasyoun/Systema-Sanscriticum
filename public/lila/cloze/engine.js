/* ============================================================
   Cloze (fill-in-the-blank) exercise engine.
   Renders a passage with dropdown blanks from a plain config
   object. The learner picks the right word for each blank.
   No dependencies, no network.

   Usage:
     ClozeExercise.mount(containerEl, config);
   where config = {
     task:     "Выберите нужный глагол.",       // optional instruction line
     feedback: "Отлично, верное решение!",       // shown when every blank is correct
     locale:   "en",                           // optional controls language (default ru)
     shuffle:  true,        // optional (default true) — shuffle each blank's options
     segments: [
       "गजः ",                                   // string = literal text
       { options: ["गच्छति","तिष्ठति","लसति"],   // object = a blank
         answer: 0,             // index into options (source lists correct first)
         gloss: "идет" },       // optional Russian hint
       "। नेत्रं ",
       { options: [...], answer: 0, gloss: "дрожит" },
       ...
     ]
   }
   `answer` may be an index (into the ORIGINAL options order) or the
   correct value string itself. Options are shuffled at render, but
   correctness is tracked by value, so the answer always resolves.
   ============================================================ */
(function (global) {
  "use strict";

  var resultDescriptionSeq = 0;
  var UI = {
    ru: {
      showHints: "Показать подсказки", hideHints: "Скрыть подсказки",
      check: "Проверить", reset: "Заново", timer: "Время раунда",
      blank: "Пропуск ", filled: "Заполнено ", correct: "Верно ", of: " из ",
      correctAnswer: "Ответ верный.", wrongAnswer: "Ответ неверный.",
      success: "Задание выполнено верно."
    },
    en: {
      showHints: "Show hints", hideHints: "Hide hints",
      check: "Check", reset: "Start over", timer: "Round timer",
      blank: "Blank ", filled: "Filled: ", correct: "Correct: ", of: " of ",
      correctAnswer: "Correct answer.", wrongAnswer: "Incorrect answer.",
      success: "Exercise completed correctly."
    }
  };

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
  // resolve a blank's correct VALUE (string) from answer index-or-value
  function correctValue(blank) {
    var opts = blank.options || [];
    if (typeof blank.answer === "number") return opts[blank.answer];
    if (blank.answer != null) return String(blank.answer);
    return opts[0]; // LearningApps convention: correct is listed first
  }

  function mount(container, cfg) {
    cfg = cfg || {};
    var segments = cfg.segments || [];
    var blanks = segments.filter(function (s) {
      return s && typeof s === "object" && s.options && s.options.length;
    });
    if (!blanks.length) {
      container.innerHTML = '<p style="color:#b23b2e;font-family:sans-serif">' +
        'Нужен хотя бы один пропуск с вариантами ответа.</p>';
      return null;
    }
    var lang = cfg.locale === "en" ? "en" : "ru";
    var ui = UI[lang];
    function withUILanguage(element) {
      if (lang === "en") element.lang = lang;
      return element;
    }
    var doShuffle = cfg.shuffle !== false;
    var hasGloss = blanks.some(function (b) { return b.gloss; });

    container.classList.add("clozex");
    container.innerHTML = "";

    if (cfg.task) container.appendChild(withUILanguage(el("p", "task", esc(cfg.task))));

    // toolbar
    var toolbar = withUILanguage(el("div", "toolbar"));
    var hintBtn  = el("button", "ghost", ui.showHints);
    hintBtn.setAttribute("aria-pressed", "false");
    var checkBtn = el("button", "primary", ui.check);
    var resetBtn = el("button", "ghost", ui.reset);
    var spacer   = el("span", "spacer");
    // H4840 — visible round stopwatch (MG 14-09-2026).
    var timerEl  = el("span", "timer", "0:00");
    timerEl.setAttribute("role", "timer");
    timerEl.setAttribute("aria-label", ui.timer);
    var score    = el("span", "score");
    var checkStatus = el("span", "check-status");
    checkStatus.setAttribute("role", "status");
    if (hasGloss) toolbar.appendChild(hintBtn);
    toolbar.appendChild(checkBtn);
    toolbar.appendChild(resetBtn);
    toolbar.appendChild(spacer);
    toolbar.appendChild(timerEl);
    toolbar.appendChild(score);
    toolbar.appendChild(checkStatus);
    container.appendChild(toolbar);

    // These descriptions are referenced only for checked fields.
    var resultPrefix = "lila-cloze-result-" + (++resultDescriptionSeq);
    function addDescription(kind, text) {
      var desc = el("span", "", text);
      if (lang === "en") {
        desc.lang = lang;
        desc.textContent = kind === "correct" ? ui.correctAnswer : ui.wrongAnswer;
      }
      desc.id = resultPrefix + "-" + kind;
      desc.hidden = true;
      container.appendChild(desc);
      return desc.id;
    }
    var correctDescription = addDescription("correct", "Ответ верный.");
    var wrongDescription = addDescription("wrong", "Ответ неверный.");

    // passage
    var passage = el("div", "passage");
    container.appendChild(passage);

    // feedback
    var feedback = withUILanguage(el("div", "feedback",
      '<span class="om">🕉</span><span>' +
      esc(cfg.feedback || ui.success) + '</span>'));
    container.appendChild(feedback);

    // one control record per blank
    var controls = [];

    // H4840 — per-blank difficulty timing + the visible stopwatch.
    var roundStart = 0;
    var timerStart = 0;
    var timerFrozen = false;
    var timerHandle = null;

    function now() {
      return (typeof performance !== "undefined" && performance.now)
        ? performance.now() : Date.now();
    }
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

    function clearMarks() {
      controls.forEach(function (ct) {
        ct.wrap.classList.remove("correct", "wrong");
        ct.mark.textContent = "";
        ct.select.removeAttribute("aria-describedby");
      });
      checkStatus.textContent = "";
      feedback.classList.remove("show");
    }
    function answeredCount() {
      return controls.reduce(function (n, ct) {
        return n + (ct.select.value ? 1 : 0);
      }, 0);
    }
    function updateScore() {
      score.textContent = ui.filled + answeredCount() + " / " + controls.length;
    }

    function blankLabel(num, gloss) {
      return ui.blank + num + (gloss && container.classList.contains("show-hints") ? (" — " + gloss) : "");
    }

    function makeBlank(blank, num) {
      var wrap = el("span", "blank");
      var select = withUILanguage(document.createElement("select"));
      select.className = "cloze-select";
      select.setAttribute("aria-label", blankLabel(num, blank.gloss));

      var ph = document.createElement("option");
      ph.value = ""; ph.textContent = "—"; ph.disabled = true; ph.selected = true;
      select.appendChild(ph);

      var opts = doShuffle ? shuffleArr(blank.options) : blank.options.slice();
      opts.forEach(function (v) {
        var o = document.createElement("option");
        o.value = v; o.textContent = v;
        select.appendChild(o);
      });
      wrap.appendChild(select);

      var mark = el("span", "mark", "");
      mark.setAttribute("aria-hidden", "true");
      wrap.appendChild(mark);

      if (blank.gloss) {
        var g = el("span", "gloss", esc(blank.gloss));
        wrap.appendChild(g);
      }

      var correct = correctValue(blank);
      // H4840 — per-blank record: ms = time from build() to the first choice
      // made in this blank; wrong = checks that scored it incorrectly.
      var ct = {
        wrap: wrap, select: select, mark: mark,
        num: num, gloss: blank.gloss,
        correct: correct,
        label: blank.gloss || correct,
        ms: null,
        wrong: 0
      };

      select.addEventListener("change", function () {
        if (ct.ms === null) {
          ct.ms = Math.max(0, Math.round(now() - roundStart));
        }
        clearMarks();
        updateScore();
      });

      controls.push(ct);
      return wrap;
    }

    function build() {
      controls = [];
      passage.innerHTML = "";
      checkStatus.textContent = "";
      feedback.classList.remove("show");
      roundStart = now();   // H4840
      timerReset();
      var blankNum = 0;
      segments.forEach(function (seg) {
        if (seg && typeof seg === "object" && seg.options && seg.options.length) {
          blankNum++;
          passage.appendChild(makeBlank(seg, blankNum));
        } else {
          // literal text — preserve line breaks authored as \n
          var text = String(seg == null ? "" : seg);
          var parts = text.split("\n");
          parts.forEach(function (p, i) {
            if (i > 0) passage.appendChild(document.createElement("br"));
            if (p) passage.appendChild(document.createTextNode(p));
          });
        }
      });
      updateScore();
    }

    function check() {
      var correct = 0;
      var allFilled = true;
      controls.forEach(function (ct) {
        ct.wrap.classList.remove("correct", "wrong");
        var val = ct.select.value;
        if (!val) {
          allFilled = false;
          ct.mark.textContent = "";
          ct.select.removeAttribute("aria-describedby");
          return;
        }
        var ok = val === ct.correct;
        ct.select.setAttribute("aria-describedby", ok ? correctDescription : wrongDescription);
        if (ok) {
          ct.wrap.classList.add("correct");
          ct.mark.textContent = "✓";
          correct++;
        } else {
          ct.wrap.classList.add("wrong");
          ct.mark.textContent = "✕";
          ct.wrong++;   // H4840 — difficulty signal
        }
      });
      score.textContent = ui.correct + correct + " / " + controls.length;
      if (lang === "en") {
        checkStatus.textContent = ui.correct + correct + ui.of + controls.length + ".";
      } else {
        checkStatus.textContent = "Верно " + correct + " из " + controls.length + ".";
      }
      var solved = allFilled && correct === controls.length;
      feedback.classList.toggle("show", solved);
      if (solved) {
        timerStop();          // H4840
        exposeRoundResult();
      }
    }

    // H4840 — per-blank results for telemetry.js: l = gloss (or the answer
    // itself when the blank has no gloss), r = the correct word, ms = time to
    // the first choice in that blank, wrong = checks that scored it wrong.
    function exposeRoundResult() {
      var items = controls.map(function (ct) {
        return {
          l: ct.label,
          r: ct.correct,
          ms: (typeof ct.ms === "number") ? ct.ms : 0,
          wrong: ct.wrong || 0
        };
      });
      window.SGX_ROUND_RESULT = {
        hints: container.classList.contains("show-hints") ? 1 : 0,
        items: items
      };
    }

    hintBtn.addEventListener("click", function () {
      var on = container.classList.toggle("show-hints");
      hintBtn.setAttribute("aria-pressed", String(on));
      hintBtn.textContent = on ? ui.hideHints : ui.showHints;
      controls.forEach(function (ct) {
        ct.select.setAttribute("aria-label", blankLabel(ct.num, ct.gloss));
      });
    });
    checkBtn.addEventListener("click", check);
    resetBtn.addEventListener("click", build);

    build();
    return { check: check, reset: build, element: container };
  }

  global.ClozeExercise = { mount: mount };
})(window);
