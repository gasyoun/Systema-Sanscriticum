# H8792 — Nala XII.4–7 recall pilot: verified state, 06-12-2026

_Created: 06-12-2026 · Last updated: 06-12-2026_

_Dr. Mārcis Gasūns_

## What this note is

A dated, verifiable status snapshot of PR #4653 (`pilot/nala-recall-h8792`) taken by an
unattended DeepSeek worker unit (budget 45 min) on 06-12-2026. The implementation is NOT
re-asserted here: the branch is the artifact. This note records what was **checked** and what
still blocks the close of H8792.

## What exists on the branch (verified by `git diff --stat` vs the merge-base)

- `app/Services/Recall/RecallPilot.php`, `RecallPilotReport.php`, `app/Models/RecallPrompt.php`
- `app/Http/Controllers/RecallPilotController.php` (169 lines) + `routes/web/03-student-cabinet.php`
- `app/Services/Reading/ReadingWordCollector.php` (token save)
- `resources/data/nala_course/nala-12-4-7.json` — the real four-verse pack (575 lines)
- `app/Http/Controllers/CourseReadingPackController.php` split out of `ReadingPackController.php`
- Three test suites: `NalaPilotPackTest`, `NalaRecallPilotJourneyTest` (303 lines, learner→teacher
  journey), `RecallPilotReportTest` (163 lines, distinct readers / savers / due / returning)
- `docs/ARCHITECTURE_RECALL_PILOT_H8792_2026-12-03.md`, `config/recall_pilot.php`,
  migration `create_recall_prompts_table`

## What blocks the close

| Check | Result | Evidence |
|---|---|---|
| PR #4653 state | OPEN, `mergeable=CONFLICTING` (`mergeStateStatus=DIRTY`) vs `main` @ 587ec258 | `gh pr view 4653 --json mergeable,mergeStateStatus` |
| `PHP 8.3 — tests` | **FAIL** — 8629 tests, 1 failure | run 47199215453 / job 144586033920 |
| `Frontend build (Vite + Tailwind)` | **FAIL** at setup, exit code 1 after 27 s | run 47199215453 / job 144586034037 |
| Independent verifier pass (handoff §Verifier) | NOT RUN | — |

The branch base is `b55bc2b5` (03-12-2026); `main` has moved ~3 days since, so a rebase is the
first step: both failures may be base-drift (lockfile / env inventory) rather than pilot logic —
that hypothesis is **not yet tested** and must not be reported as a conclusion.

## Not reproducible in this unit

- Committed spec inputs named by the handoff — `Documents/Наль — глава 12, шлоки 4–7.md` and
  `Documents/Systema student learning baseline pilot 2026-12-03.md` — were **not found** on this
  box (`find` over `~/Documents`, `~/Library/Mobile Documents`, depth 4). The four-verse pack in
  the branch (`resources/data/nala_course/nala-12-4-7.json`) is the only textual source present.
- Local test execution: the fresh worktree has no `vendor/`, and the unit budget did not allow a
  `composer install` + suite run.

## Next unit (cheap, in order)

1. `git rebase origin/main` in a fresh worktree off `origin/pilot/nala-recall-h8792`; resolve
   `ReadingPackController` / `03-student-cabinet` / `config/cohort_courses` overlaps.
2. Re-run CI; read the single PHPUnit failure by name (`--log-failed` did not surface it in this
   unit — fetch the raw job log once CI is green on the rebase).
3. Fix the Vite job (27 s exit-1 = setup step, likely `npm ci` lockfile drift after the rebase).
4. Run the independent verifier pass on the four-verse pack: learner reads → saves a word →
   simulated +7 days → returns → sees original sentence with target highlighted → submits a
   free-text first answer; teacher scores passage meaning; report the six counts separately.
5. Only then close H8792 with the PR as acceptance evidence.
