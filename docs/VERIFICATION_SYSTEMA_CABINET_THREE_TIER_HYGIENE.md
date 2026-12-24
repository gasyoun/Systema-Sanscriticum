# VERIFICATION — Systema-Sanscriticum cabinet three-tier hygiene

_Created: 14-12-2026 · Last updated: 14-12-2026_

_Dr. Mārcis Gasūns_

Companion to
[PLAN_SYSTEMA_CABINET_THREE_TIER_HYGIENE_2026-12.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/PLAN_SYSTEMA_CABINET_THREE_TIER_HYGIENE_2026-12.md).

## Automated checks (W1a)

- `php artisan test --filter=MembershipStatusSurfacesTest` — Basic card href,
  Free/no-period zero-card behaviour, `features.club_membership` OFF zero-change pin.
- `php artisan test --filter=CabinetDocsFreshnessTest` — manual §16 matches live offer.
- Golden-page render test — trial-request number equals
  `config('lesson_ai.trial_requests')` at two distinct config values.
- Money/access regression classes named in the handoff (checkout/webhook untouched
  is the acceptance claim — the diff must not touch `PaymentController`).
- Pint on touched PHP files.

## Prod probes (read-only, after merge auto-deploy)

- Basic subscriber cabinet: card renders, «Продлить» href is the Basic checkout,
  target resolves (no 404/409) for the live Basic case and refused cleanly otherwise.
- `/klub` source: trial-request number equals config on the enabled three-tier page.
- Flags unchanged in W1a; in W1b probes, record reader/trainers status codes
  before/after (packet only — no change expected).

## Acceptance

- W1a: all focused classes green in CI; diff contains no payment/entitlement code;
  S-H1 visible number unchanged at current config.
- W1b: packet document merged with timestamped probe evidence; zero prod writes
  (env/config/cache untouched — probe log is the evidence).
- Any stop condition from the autonomy contract produces a report naming the
  blocking probe/test output, and the wave halts there.
