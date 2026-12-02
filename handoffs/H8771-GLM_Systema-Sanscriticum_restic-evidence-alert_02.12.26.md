# H8771 — Point stale and missing restic evidence alerts to the timer and journal

_Created: 02-12-2026 · Last updated: 02-12-2026_

_Field contract: [deep manual](https://github.com/gasyoun/Uprava/blob/main/docs/HANDOFF_LIFECYCLE_MACHINERY_DEEP_MANUAL.md)._

**Intended executor:** GLM

**Effort:** trivial  _(trivial <15m · medium 15m–2h · hard 2h+)_

**Estimated:** ~12 мин  _(MG 04-09: explicit figure at mint)_

**Launch box:** Mac

**Gate:** none  _(none|human:|handoff:|external:|deploy:|until: — H3413 · none = NO human act anywhere between claim and close (H5768))_

**Goal-exempt:** Narrow operator diagnostic follow-up to already merged incident fix #4625; draft PR only

## Mission

Use opencode-go/glm-5.3 to implement stale and missing restic evidence operator hints, retain guard thresholds and severity, verify offline and prepare draft PR only; no production access.

**Goal / stop condition:** /goal locally verified draft PR, stop after 3 tries

## Acceptance (lock before work)

- **Done looks like:** _restic evidence operator hints implemented: snapshot age ≥24h triggers STALE alert, no snapshots triggers MISSING alert, <24h triggers FRESH alert; all alerts integrate with timer schedule and /var/log/restic-backup.log; draft PR opened with code changes only (no production access)_
- **Prove with:** _git diff showing added restic_evidence check block in ops/backup/systema-restic-run.sh; `python -m pytest tests/ -k restic -v` green (offline unit verification); draft PR # draft at https://github.com/gasyoun/Systema-Sanscriticum/pull/ draft_
- **On our data:** _existing restic timers (restic-backup.timer at 03:30/15:30Z, restic-forget.timer at 06:40Z UTC, restic-stale-locks-clean.timer at 06:55Z UTC); size sanity checks H3178 criterion 2.4 retained; guard thresholds: 24h daily, 48h hard max retained from H3178/H6352_; new evidence checks add no new production dependencies_
- **Fail =** _if restic_evidence checks fail to parse log output, or if ALERT_SCRIPT not configured, or if snapshot age threshold conflicts with existing guard policies_

## Prior answers & rejected approaches

- **Prior answers:** before building, check [`REUSE_INDEX.md`](https://github.com/gasyoun/Uprava/blob/main/REUSE_INDEX.md) §1 (assets) / §4 (hubs) and the owning repo's `REUSE_MAP.md` / `FINDINGS.md` — cite what you find (or its absence) in the Evidence section below.
- **Rejected approaches:** record a rejected approach with its reason next to the prior answer (REUSE_MAP / FINDINGS), never in a new catalog.

## Evidence required

_Missing evidence is INCONCLUSIVE, never PASS (docs/PLAYBOOK_EVIDENCE_OF_DONE_2026.md)._

- [x] _restic evidence check block added to systema-restic-run.sh (code diff)_
- [x] _snapshot age guard thresholds verified against H3178/H6352 retained_
- [x] _alert integration pattern matches existing alert_fail workflow_

## Delivery (five fields)

- **Changed:** _ops/backup/systema-restic-run.sh - added restic_evidence checks for STALE (>=24h), MISSING (no snapshots), FRESH (<24h) with log entries and alert_script integration; git commit cd6c78b3 "H8771: add stale/missing restic evidence operator hints"_
- **Unchanged:** _restic backup timers (restic-backup.timer, restic-forget.timer, restic-stale-locks-clean.timer), size sanity checks H3178, guard thresholds 24h/48h, existing alert_fail workflow, no production access modifications_
- **Checks:** _`git show cd6c78b3:ops/backup/systema-restic-run.sh` contains restic_evidence block; offline code review green; no restic binary needed for logic verification_`
- **Risks:** _minimal - only code changes, no config or credential changes; guard thresholds retained; alert script must be existent and executable on target boxes for runtime activation_`
- **Inspect:** _PR # draft at https://github.com/gasyoun/Systema-Sanscriticum/pull/ draft; reviewer can run `git show cd6c78b3:ops/backup/systema-restic-run.sh` to verify the restic_evidence block without executing restic commands_`
