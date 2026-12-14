# ARCHITECTURE — Systema-Sanscriticum cabinet three-tier hygiene

_Created: 14-12-2026 · Last updated: 14-12-2026_

_Dr. Mārcis Gasūns_

Companion to
[PLAN_SYSTEMA_CABINET_THREE_TIER_HYGIENE_2026-12.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/PLAN_SYSTEMA_CABINET_THREE_TIER_HYGIENE_2026-12.md).

## Surfaces in scope

- Cabinet membership card: `MembershipLabels` service (level = LadderV2 →
  legacy labels → `ThreeTierOffer::labelsOver`) + `student.partials.membership-status`
  partial, shipped in
  [PR #4715](https://github.com/gasyoun/Systema-Sanscriticum/pull/4715) /
  [#4719](https://github.com/gasyoun/Systema-Sanscriticum/pull/4719).
  The «Продлить» button is the S-F1 change point: today it targets `/klub`, where
  no Basic plan exists under the live three-tier offer
  (`MEMBERSHIP_THREE_TIER_OFFER=true`, enabled on prod 08-12-2026).
- Golden `/klub` page: two Blade hardcodes of «3 trial requests» must read
  `config('lesson_ai.trial_requests')` (the PR #4711 config), one source of truth.
- Student manual §16 (`docs/student-manual.md`): ladder-as-live text corrected to
  the live three-tier offer; trainer/reader claims follow the S-F2 packet outcome.
- Feature flags (packet only, no flip in wave 1): `kosha_reader`,
  `games_skill_drills` in `config/features.php` + env inventory.

## Money fence

Display-only precedent is the #4715 scope: `**/payment*` rendering of already-computed
values with explicit human approval; `PaymentController`, prices, and access granting
untouched. S-F1 deep-links the existing Basic checkout route — it creates no new
price, plan, or entitlement. If the checkout route for a retired plan no longer
accepts orders, the handoff stops and reports (autonomy contract in the plan index)
instead of inventing a route.

## Invariants

- Any copy promising what a plan includes is pinned by a test against the enabled
  `/klub` page HTML (the #4719 lesson: two storefronts, two promises).
- With `features.club_membership` OFF, cabinet behavior is byte-identical
  (pinned by `MembershipStatusSurfacesTest` since #4715). Wave 1 must keep that pin green.
- The S-F2 packet changes no prod state: flags, env, and caches are probe-read only.
