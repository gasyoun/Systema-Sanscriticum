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

- **Done looks like:** _<concrete artifact, not a verb>_
- **Prove with:** _<command / PR / test>_
- **On our data:** _<fixture / baseline>_
- **Fail =:** _<named stop>_

## Prior answers & rejected approaches

- **Prior answers:** before building, check [`REUSE_INDEX.md`](https://github.com/gasyoun/Uprava/blob/main/REUSE_INDEX.md) §1 (assets) / §4 (hubs) and the owning repo's `REUSE_MAP.md` / `FINDINGS.md` — cite what you find (or its absence) in the Evidence section below.
- **Rejected approaches:** record a rejected approach with its reason next to the prior answer (REUSE_MAP / FINDINGS), never in a new catalog.

## Evidence required

_Missing evidence is INCONCLUSIVE, never PASS (docs/PLAYBOOK_EVIDENCE_OF_DONE_2026.md)._

- [ ] _<artifact 1>_
- [ ] _<artifact 2>_
- [ ] _<own-data canary>_

## Delivery (five fields)

- **Changed:** _<what changed>_
- **Unchanged:** _<what stayed>_
- **Checks:** _<command + PASS/FAIL>_
- **Risks:** _<risks>_
- **Inspect:** _<verifier opens first>_
