# PLAN — Systema-Sanscriticum cabinet three-tier hygiene (2026-12)

_Created: 14-12-2026 · Last updated: 14-12-2026_

_Dr. Mārcis Gasūns_

Staged by `/ask-batch` (December 2026 window, slice 1) — see the staging manifest
[ASK_BATCH_STAGING_2026-12.md](https://github.com/gasyoun/Uprava/blob/main/ASK_BATCH_STAGING_2026-12.md)
in Uprava. **Nothing in this plan executes until a queued handoff is launched.**
Prior-art consumed, not rebuilt: the membership cabinet card
([PR #4715](https://github.com/gasyoun/Systema-Sanscriticum/pull/4715) +
[#4719](https://github.com/gasyoun/Systema-Sanscriticum/pull/4719)), the paid
lesson-AI gate ([PR #4711](https://github.com/gasyoun/Systema-Sanscriticum/pull/4711)),
and the cabinet-map audit of 01-12-2026 recorded in
[.ai_state.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/.ai_state.md).

## Layer documents

- [ROADMAP_SYSTEMA_2026-12.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/ROADMAP_SYSTEMA_2026-12.md) — waves and gates
- [ARCHITECTURE_SYSTEMA_CABINET_THREE_TIER_HYGIENE.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/ARCHITECTURE_SYSTEMA_CABINET_THREE_TIER_HYGIENE.md) — surfaces, flags, money fence
- [IMPLEMENTATION_SYSTEMA_CABINET_THREE_TIER_HYGIENE.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/IMPLEMENTATION_SYSTEMA_CABINET_THREE_TIER_HYGIENE.md) — wave steps per handoff
- [VERIFICATION_SYSTEMA_CABINET_THREE_TIER_HYGIENE.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/VERIFICATION_SYSTEMA_CABINET_THREE_TIER_HYGIENE.md) — tests, prod probes, acceptance

## Decisions taken

| # | Decision | Source |
|---|---|---|
| S-F1 | Retired-Basic subscriber's cabinet «Продлить» button deep-links to Basic checkout (display-only; no `PaymentController`, prices, or entitlement logic touched) | MG ruling, interactive round 1, 14-12-2026 |
| S-F2 | Prepare a `kosha_reader` + `games_skill_drills` activation packet (runbook, pre/post probes, rollback); a human flips the prod flags; manual §16 aligns at flip | MG ruling, interactive round 1, 14-12-2026 (batch recommended docs-align-only; ruling stands as given) |
| S-F3 | `LESSON_AI_ENABLED` stays OFF until the recorded 01-01-2027 gate; plan carries an activation packet only, no flip | `(default, not separately ruled)` |
| S-F4 | `homework_frame_gate` activation + image-OCR follow-up for 24 textless homework files are later waves, not wave 1 | `(default, not separately ruled)` |
| S-F5 | PQC human residuals (ed25519/`.madeline` rotation, internal SHA-1/MD5 lanes, `N8N_ENCRYPTION_KEY` length) are human-owned runbook items, recorded outside this plan's waves | `(default, not separately ruled)` |
| S-H1 | Golden `/klub` page hardcoded «3 trial requests» (2 Blade places) becomes `config('lesson_ai.trial_requests')`-driven | `(default, not separately ruled)` — dominant option, single source of truth already exists |
| S-H2 | Student manual §16 ladder text corrected to the live three-tier offer | `(default, not separately ruled)` |

## Wave 1 (queued handoffs)

| Handoff slug | Model tier | Deliverable |
|---|---|---|
| `systema-cabinet-three-tier-hygiene-w1` | DeepSeek (retiered from Sonnet tier 14-12-2026: Claude lanes budget-gated at mint, exit 11) | S-F1 direct Basic checkout link + S-H1 config-driven trial count + S-H2 manual §16, with tests |
| `systema-reader-games-activation-packet` | DeepSeek (retiered from Sonnet tier 14-12-2026: Claude lanes budget-gated at mint, exit 11) | S-F2 activation packet document (no prod change; flip stays a human step) |

Later waves (not minted by this batch): S-F3/S-F4 flag packets after their gates;
§16 reader/games training-surface follow-ups only if the activation packet's probes
show a content gap.

## Autonomy contract

- Scope fence: display and configuration only. `PaymentController`, prices,
  entitlement predicates, and money movement are out of scope unless a test proves
  the display change needs them — then stop (below).
- Stop policy: stop and report when a step needs a prod write, a flag flip, or a
  school/product decision not listed above; stop when a focused test class goes red
  for a reason outside the diff. A stop report names the blocking evidence, not a guess.
- Ambiguity policy: the smallest change that satisfies the ruling wins; wording that
  copies live `/klub` promises must be pinned by a test against the enabled page
  (the #4719 lesson). Ambiguities are resolved toward the recorded rulings, never
  toward new product meaning.
- Every wave lands by PR with green focused tests; merge auto-deploys, so the
  deploy step is a read-only prod probe, never a manual deploy action.

## Open @DECIDE

None.

_Dr. Mārcis Gasūns_
