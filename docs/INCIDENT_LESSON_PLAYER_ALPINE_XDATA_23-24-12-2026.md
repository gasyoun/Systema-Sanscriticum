_Created: 24-12-2026 · Last updated: 24-12-2026_

# Incident 23–24-12-2026: student lesson video player — raw JavaScript leaks into the page

_Sev-1 postmortem (template H4081). Triage + hotfix by deepseek-flash (DSH), 24-12-2026. Fix: [PR #6200](https://github.com/gasyoun/Systema-Sanscriticum/pull/6200)._

## Summary

Every student lesson page rendered raw JavaScript above the video player. The Alpine `x-data` attribute on `.lesson-layout` was cut short by a literal `"` inside the `escapeHtml()` regex `.replace(/"/g, '&quot;')`. The browser therefore treated the rest of the Alpine component as markup/text, Alpine never mounted, and the player's `selectPlayer`, `seekTo`, and resume handlers never initialised. Both the lesson layout and this component are shared, so the break was independent of video provider, transcript, or individual student.

The bad markup was deployed on **2026-12-23 at 15:30:59 UTC (18:30:59 MSK)** as `a8b329e04` (previous prod `1e2c760c8`). It was introduced by hardening commit [`f5e9b70838`](https://github.com/gasyoun/Systema-Sanscriticum/commit/f5e9b70838) in PR [#5807](https://github.com/gasyoun/Systema-Sanscriticum/pull/5807), merged 15:03:42 UTC. The user reported it with a screenshot at **2026-12-24 08:12:47 UTC (11:12:47 MSK)**; the phone screenshot clock showed 20:26 MSK on 23-12.

## Impact

- All student lesson pages (`GET /c/{slug}/u/{lessonId}`) since the bad deploy.
- Available nginx access logs after the bad deploy through the report contain **26 successful (HTTP 200) lesson-page requests from 5 source IPs**, including **16 requests in the 17:00 UTC hour on 23-12** (20:00 MSK), matching the report window. Through the recovery there were 29 requests from 7 source IPs. Source IPs are not authenticated users, so the distinct-student denominator is not derivable from nginx alone.
- The lesson route still returned HTTP 200; status-level smoke checks cannot see a client-side Alpine/DOM failure.

## Timeline (UTC)

| Event | When | Evidence |
|---|---|---|
| Introducing change authored | 2026-12-23 12:32:05 UTC | commit `f5e9b70838` (`Harden anons API, API user payload, VK magnet auth, and transcript access`) |
| PR #5807 merged | 2026-12-23 15:03:42 UTC | GitHub PR metadata; merge `a8b329e04` |
| **broke_at** (first prod traffic) | 2026-12-23 15:30:59 UTC | `auto_deploy.log`: `деплой завершён: 1e2c760c8 → a8b329e04`, health OK |
| **detected_at** | 2026-12-24 08:12:47 UTC | user report + screenshot; **no automated detection** |
| Hotfix merged | 2026-12-24 08:41:16 UTC | [PR #6200](https://github.com/gasyoun/Systema-Sanscriticum/pull/6200), merge `2e6a95e2d` |
| **recovered_at** | 2026-12-24 08:43:08 UTC | `deploy.sh` exit 0 (`9f3a504aa..2e6a95e2d`, `deploys.log`); prod HEAD is `2e6a95e2d` and `git merge-base --is-ancestor 2e6a95e2d HEAD` = 0 |

**Exposure:** ~16 h 42 min from bad deploy to human report; **17 h 12 min 09 s** until production recovery.

## Root cause (system gap, not a person)

The server renders a large JavaScript object inside a double-quoted HTML attribute:

```blade
<div ... x-data="{ ... escapeHtml(text) { ... } ... }">
```

Commit `f5e9b70838` added this helper to stop transcript highlighting from inserting raw HTML through `x-html`:

```js
.replace(/"/g, '&quot;')
```

The literal `"` ends the HTML attribute during parsing — JavaScript string rules do not apply to the attribute delimiter. The HTML parser then turns the remaining component source into malformed attributes and visible text. The helpers were also written with `&amp;`, `&lt;`, `&gt;`, `&quot;`, `&#39;` directly in the attribute: even a quote-only fix would let the browser decode them before Alpine sees them, making `escapeHtml()` a no-op.

Why it reached production:

1. The new test [`LessonTranscriptHighlightEscapeTest`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/tests/Feature/Student/LessonTranscriptHighlightEscapeTest.php) checked source substrings in the `.blade.php` file, not the HTML produced by rendering it. It stayed green on the broken template.
2. No test parsed the rendered `x-data` attribute or asserted that the player's methods were still part of the DOM state.
3. HTTP smoke/probe checks report status and server-side probes, not a client-side Alpine/DOM health verdict. The page returned 200 while its player was unusable.

## Detection

**None automated.** A human sent the screenshot. The user-visible source leak was observable in the DOM, but no monitor or test checked the rendered lesson DOM.

## Fix

The hotfix keeps the security intent and makes the inline JavaScript safe for HTML attribute parsing:

```js
return String(text)
    .replace(/&/g, '\x26amp;')
    .replace(/</g, '\x26lt;')
    .replace(/>/g, '\x26gt;')
    .replace(/\x22/g, '\x26quot;')
    .replace(/'/g, '\x26#39;');
```

- `\x22` matches the double quote without placing a literal delimiter in the attribute.
- The JS hex-escaped ampersands survive HTML decoding, so JavaScript receives `&amp;`, `&lt;`, `&gt;`, `&quot;`, `&#39;` as intended.

The new DOM-level test [`LessonPlayerXDataAttributeTest`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/tests/Feature/Student/LessonPlayerXDataAttributeTest.php) renders `student.lesson`, parses the response as HTML, and asserts that the complete `x-data` state (including `seekTo(sec)` and `resumePlayback()`) survives while `seekTo(sec)` is no longer visible page text. It also pins the delivered HTML-safe escaping expressions. The new test failed on the broken code (the parsed attribute ended at `.replace(/`) and passed after the fix.

The cabinet-doc freshness guard required by `CabinetDocsFreshnessTest` was updated in the same PR (`docs/student-manual.md`, Last updated 24-12-2026).

## AI involvement (fact, never fault)

| Lane / agent | Model | What it changed |
|---|---|---|
| Introducing hardening — commit `f5e9b70838`, PR #5807 | Cursor Agent | added `escapeHtml()`/query escaping and a source-text test; no HTML-context test existed |
| Triage + hotfix + verification (this session) | deepseek-flash (DSH) | matched screenshot to template, identified the quote and entity-decoding defect, patched the Blade escaping, added the DOM regression test, ran targeted + CI checks, deployed, verified production |
| CI on the introducing PR | — | green: no check parsed rendered `x-data`; the missing guard is the finding |

Swap test: any executor adding HTML entities to an Alpine attribute and running the same source-only test produces this broken page; the cause is the missing HTML-context contract and guard.

## Action items (each carries all five columns)

| Action (system fix) | Owner | Priority | Measurable end state | Tracking row |
|---|---|---|---|---|
| Add a rendered-DOM regression test for the lesson `x-data` and escaping semantics | deepseek-flash (DSH) | P0 | test red on `a8b329e04` / `159cb398b^`, green on the fix; `php artisan test --filter=LessonPlayerXDataAttributeTest` = 1 passed / 8 assertions | [PR #6200](https://github.com/gasyoun/Systema-Sanscriticum/pull/6200) |
| Deploy through `deploy.sh`, prove prod HEAD contains the fix, confirm the live lesson HTML no longer leaks `seekTo(sec)` | deepseek-flash (DSH) | P0 | deployed SHA is an ancestor of prod HEAD; rendered page DOM has full `x-data`; zero raw-code text | [PR #6200](https://github.com/gasyoun/Systema-Sanscriticum/pull/6200); this incident log row |
| Extend the post-deploy guard beyond a feature test to a synthetic rendered-page smoke so malformed Alpine HTML turns a probe red | @pe4kinsmart-tech | P1 | a deliberately broken `x-data` makes the new smoke fail; green after fix; runs against the rendered student lesson surface | [issue #6201](https://github.com/gasyoun/Systema-Sanscriticum/issues/6201) |

## Production verification

After the documented `deploy.sh`, an in-process render of production `student.lesson` under the www-data smoke student (inside a rolled-back transaction) returned HTTP 200. The parsed DOM has one `[data-lesson-ai-scope]`; its `x-data` contains `escapeHtml(text)`, `seekTo(sec)`, `resumePlayback()`, and the JS hex entities; visible document text does not contain `seekTo(sec)`.

`www-data cabinet:probe` still reports pre-existing unrelated alert-lane, backup-fresh, and failed-unit findings; none is the lesson-player defect. CI for the PR was 25 success / 2 skipped, including the full PHP 8.3 suite. A Windows-local full suite run reported 40 environment-specific errors and 9 failures in unrelated asset-path/ffmpeg tests; the targeted player tests and CI matrix are green.

## Blameless-language checklist

- [x] No person or lane is named as root cause — the cause is a missing HTML-context contract and DOM guard.
- [x] Swap test passes (any executor with the same hardening code and source-only test reproduces the break).
- [x] Every cause answers "why did no guard catch it" — source-only test and status-only probes are the findings.
- [x] AI involvement recorded as fact (lanes, models, what each changed).
- [x] Action items are system fixes (tests/probe), never "be more careful".

_Dr. Mārcis Gasūns_
