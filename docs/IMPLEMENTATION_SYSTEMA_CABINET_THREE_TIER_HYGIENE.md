# IMPLEMENTATION — Systema-Sanscriticum cabinet three-tier hygiene

_Created: 14-12-2026 · Last updated: 14-12-2026_

_Dr. Mārcis Gasūns_

Companion to
[PLAN_SYSTEMA_CABINET_THREE_TIER_HYGIENE_2026-12.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/PLAN_SYSTEMA_CABINET_THREE_TIER_HYGIENE_2026-12.md).

## W1a — cabinet hygiene (DeepSeek, medium — retiered from Sonnet tier at mint 14-12-2026)

1. S-F1: in the membership-status partial, the Basic («Оптимальный») card's
   «Продлить» button links directly to the Basic checkout route instead of `/klub`.
   Reuse the existing checkout URL builder; add no new route, price, or plan.
   Confirm the retired-plan checkout still resolves for an active Basic subscriber
   (the one live case) — if it 404s/409s, stop and report per the autonomy contract.
2. S-H1: replace the two hardcoded «3 trial requests» strings on the golden page
   with `config('lesson_ai.trial_requests')` rendering; keep the visible number
   identical at the current config value.
3. S-H2: correct `docs/student-manual.md` §16 to the live three-tier offer
   (trainer/reader sentences stay accurate for the still-OFF flags until W1b flips).
4. Tests: extend `MembershipStatusSurfacesTest` (Basic card href target + OFF-flag
   zero-change pin), `CabinetDocsFreshnessTest` for §16, and a `/klub` render test
   asserting the trial count comes from config.
5. Ship by PR; merge auto-deploys; then read-only prod probes per the verification doc.

## W1b — activation packet (DeepSeek, medium — retiered from Sonnet tier at mint 14-12-2026)

1. Probe (read-only, recorded with timestamps): current prod values of
   `kosha_reader` / `games_skill_drills` flags, reader/trainers HTTP status for a
   smoke student, and the §16 claims that depend on them.
2. Write the packet (`docs/`, dated): exact env lines, `config:cache` step,
   horizon restart note, per-surface smoke URLs, rollback (unset + cache), and the
   manual §16 sentences to flip at activation time.
3. No prod write in this handoff. The flip itself is a separate human step whose
   checklist is the packet; docs alignment lands in the same PR as the flip.

## Out of scope for wave 1

`LESSON_AI_ENABLED` (01-01-2027 gate), `homework_frame_gate` flag, PQC secret
rotation, classic-shelf renames that do not render in prod, social-login setup.
