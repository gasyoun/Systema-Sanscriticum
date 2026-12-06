# H8806 — первый окно продлений и апгрейдов членства: ценз, матрица доступа, счётчики

_Created: 06-12-2026 · Last updated: 06-12-2026_

_Handoff: [H8806](https://github.com/gasyoun/Uprava/blob/main/handoffs/H8806-DeepSeek_Systema-Sanscriticum_december-membership-window-preflight_04.12.26.md) · Package: [IMPLEMENTATION_PORTFOLIO_DECEMBER_2026 §Systema membership and reactivation](https://github.com/gasyoun/Uprava/blob/main/docs/IMPLEMENTATION_PORTFOLIO_DECEMBER_2026.md) · Review: [PORTFOLIO_REVIEW_SYSTEMA_2026-12-02](https://github.com/gasyoun/Uprava/blob/main/docs/PORTFOLIO_REVIEW_SYSTEMA_2026-12-02.md) (Q25–Q29, Q37, Q38, Q40) · Revenue/contract owner: [ROADMAP_SYSTEMA_SAMSKRTE_TIER0_2026_2027](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/ROADMAP_SYSTEMA_SAMSKRTE_TIER0_2026_2027.md) Wave 4._

Read-only receipt. **Nothing was sent, charged, or re-tiered.** The census script
[`tools/h8806_membership_window_census.php`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/tools/h8806_membership_window_census.php)
reproduces every number below and is the artefact to re-run on the recheck dates.

## 0. Pins

| Pin | Value |
|---|---|
| Prod revision | `587ec258` (`main`), the same SHA as `origin/main` at census time |
| Runtime | Laravel 13.44.1 · PHP 8.3.35 · `configurationIsCached = 1` · TZ `Europe/Moscow` |
| Census timestamp | 06-12-2026 09:05–09:20 MSK |
| `features.club_membership` | **1** (club contour live; `/klub/upgrade` reachable) |
| `features.membership_renewal_reminders` | **1** (the reminder sequence may send; the dry-run below did not) |
| `features.membership_advanced_features` | 0 |
| `features.membership_top` | **0** (top tier capped, see §2) |
| `features.membership_three_tier_offer` | **0** (H8790 three-plan contour off; legacy keys + ladder-v2 labels) |
| `membership.ladder_v2` | active (`start_date = 2026-12-01`, no override) |
| `access_window.enabled_course_ids` | `[327, 336, 396]` |
| `membership.renewal_stages` | `{"d7":7,"d3":3,"d0":0,"grace1":-1}` |

## 1. Окно продлений — ценз (point-in-time)

Two surfaces feed the sequence; both are "a dated term that is renewed with money".

### Surface A — club/subscription periods (`club_memberships`)

| Measure | Value |
|---|---|
| Rows all-time | 25 (free 24, basic 1) |
| By source | `guest_register` 24, `payment` 1 |
| Active now (`revoked_at IS NULL AND grace_until > now()`) | **7** (free 6, basic 1) |
| Renewal-cancelled («не продлевать») | 0 |
| Revoked | 18 |
| Alive in grace past `ends_at` | 1 (a free grant) |

Active-by-days-to-`ends_at`:

| Bucket | Active rows | Of which paid |
|---|---|---|
| `d0–d7` | **0** | 0 |
| `d8–d14` | 3 | 0 |
| `d15–d30` | 3 | 1 |
| past (grace-alive) | 1 | 0 |

The only **paid** period on the box:

| Period | Tier | Term | Starts | Ends | `grace_until` | Days left |
|---|---|---|---|---|---|---|
| id 29 | `basic` — «Оптимальный» | 1 мес | 2026-12-02 23:18:47 | **2027-01-02 23:18:47** | 2027-01-05 23:18:47 | 27 |

### Surface B — course access windows (`course_access_windows`, enabled scope)

| Measure | Value |
|---|---|
| Rows in scope `[327, 336, 396]` | 348 (327: 43 · 336: 97 · 396: 208) |
| Forever (`ends_at IS NULL`, never reminded) | 1 |
| **Live windows (`ends_at > now()`)** | **0** |

### Reminder journal and the live dry-run

- `membership_renewal_reminders`: **0 rows ever** — the sequence has armed zero stages since the flag went on.
- `php artisan membership:renewal-reminders` on prod, 06-12-2026 09:1x MSK (no `--send`):

```
DRY-RUN: стадий ушло 0, дедуп-пропусков 0, без каналов 0.
+-------------+--------+---------+--------+--------+--------+
| поверхность | объект | студент | стадия | каналы | статус |
+-------------+--------+---------+--------+--------+--------+
```

### Verdict on the window

**The window is not empty, but nothing is due today.** One paid term is upcoming
(`ends_at` 2027-01-02) and it arms the sequence like this:

| Stage | First day it can fire | Note |
|---|---|---|
| d7 | 2026-12-26 | `daysLeft <= 7` |
| d3 | 2026-12-30 | |
| d0 | 2027-01-02 | keys close at `ends_at` |
| grace1 | 2027-01-03 | club surface only; `grace_until` 2027-01-05 |

Surface B contributes **0** due members: all 348 windows expired by 2026-09-27 and
no new window has been granted since (the same finding as [H5823 §2](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/REPORT_H5823_RENEWAL_REMINDERS_04-10-2026.md)).
The 6 active free grants are 30-day `/register` grants: they are **not** renewal
candidates (the command excludes `tier_code = 'free'`) — they are the upgrade
cohort, §3.

## 2. Матрица доступа — живые положительные и отрицательные контроли

Evaluated with the production entitlement resolver `ClubEntitlement::allows()`
over the real tick cohorts (positive control: the 1 paid member; negative control:
the 6 free-grant members). Denominator shown per cohort.

| Capability | Minimum tier | Paid cohort allowed | Free cohort allowed |
|---|---|---|---|
| `enhanced_cabinet` | basic | **1/1** | 0/6 |
| `library` | basic | **1/1** | 1/6 |
| `standard_exercises` | basic | **1/1** | 0/6 |
| `benefits` | basic | **1/1** | 0/6 |
| `recordings` | club | 0/1 | 0/6 |
| `personalised_exercises` | club | 0/1 | 0/6 |
| `maximum_tooling` | club | 0/1 | 0/6 |
| `grammar_concordance` | club | 0/1 | 0/6 |
| `metodichki` | club | 0/1 | 0/6 |
| `private_archives` | top | 0/1 | 0/6 |
| `additive_samudra` | top | 0/1 | 0/6 |
| `teaching_glossary` | top | 0/1 | 0/6 |

How to read it — three different reasons for a `0`, and only one of them would be a defect:

1. **Positive control:** the paid «Оптимальный» member opens all four `basic` capabilities (4/4). Entitlement for what was bought works.
2. **Correct tier denial (not an exception):** the same member is denied the five `club` and three `top` capabilities — rank 10 < 20/30. This is the ladder, not a failure.
3. **Explained non-exception:** `library` is allowed for 1 of the 6 free members through the ADR-0018 п.5 "owned shelf survives the gate" branch — that student owns purchased recordings. Not a leak, and it is the one row where a free cohort count above zero is expected.

`top` is doubly ineligible: `features.membership_top = 0` and there is no `top`
tariff row on the membership course, so no «Премиум» entitlement can be sold or
must be honoured today.

### Purchasable grid (DB truth: `tariffs` where `course_id = 444` and `is_active = 1`)

| Internal key | Ladder-v2 label | 1 мес | 3 мес | 12 мес | Purchasable |
|---|---|---|---|---|---|
| `free` | Базовый | — | — | — | n/a (30-day `/register` grant, no tariff) |
| `basic` | Оптимальный | 1 000 ₽ | 2 850 ₽ | 10 200 ₽ | **yes** (tariffs 5097/5098/5099) |
| `club` | Максимальный | 2 000 ₽ | 5 700 ₽ | 20 400 ₽ | **yes** (tariffs 5038/5039/5040) |
| `standard` | (архив «в записи») | — | 5 500 ₽ | 20 000 ₽ | yes — separate axis (tariffs 5057/5058) |
| `professional` | (архив «в записи») | — | — | 35 000 ₽ | yes — separate axis (tariff 5059) |
| `top` | Премиум | — | — | — | **NO** — flag off, no tariff row |

Upgrade surface: `GET /klub/upgrade` (`membership.upgrade`) answers 200 while
`features.club_membership = 1`, and prices «Оптимальный» / «Максимальный» from the
tariff rows above (H2645 rule: DB row first, config fallback).

Eligible vs ineligible controls for the matrix, as fixtures:

| Control | Expected | Observed | Verdict |
|---|---|---|---|
| Active paid `basic` member, `library` | allow | allow | PASS (eligible) |
| Same member, `recordings` | deny | deny | PASS (ineligible, rank) |
| Same member, `private_archives` | deny | deny | PASS (ineligible, rank + flag) |
| Active free grant, `enhanced_cabinet` | deny | deny (6/6) | PASS (ineligible) |
| Free grant that owns recordings, `library` | allow | allow (1/6) | PASS (owned shelf, explained) |
| Expired/revoked period | deny all | deny all (18 revoked, not in cohort) | PASS |

## 3. Счётчики — определения, знаменатели, что считается двойным

Every scorecard names its denominator explicitly; blending them is the failure
mode the review (Q25/Q29) forbids.

**S1 · Membership renewal rate — all-active denominator (Q25).**
- Denominator: distinct users holding ≥1 live period at window start — today **7** (1 paid + 6 free grants).
- Numerator: those who start a new period after their previous `ends_at` inside the window.
- Reported **split** (`paid-renewal` on 1 · `free-regrant` on 6) and never as one blended number: a free grant renews through `/register`, a paid term renews through checkout; one blended rate today would hide the 1-member paid cohort behind six free registrations.

**S2 · Renewal rate among actually due (Q29).**
- Denominator: paid periods with `ends_at` inside the window — today **1** (period 29).
- Numerator: a new paid period starting within the due term ≤ `grace_until` (2027-01-05).
- Today: window open, numerator not yet decidable → reported as `0 of 1, window open`, not as a rate.

**S3 · Upgrade rate among eligible lower-tier members (Q26).**
- Denominator: distinct active members whose current rank is below the highest **purchasable** rank (`club` = 20) — today **7** (free 6 + basic 1), each counted **once**.
- Excluded from this denominator: `standard` / `professional` (separate archive axis, not a rank upgrade) and `top` (not purchasable). Counting `standard` here would double-count the rank-20 tie with `club`.

**S4 · Early-payment timing (Q37, links payment to the due term).**
- Measure: `days_early = days(previous period.ends_at → new payment.first_paid_at)`; `>0` early, `0` same day, `<0` inside grace.
- Today: **no renewal exists** — the only membership payment (14970, 1 000 ₽, 2026-12-02 23:18:47, `membership_basic_1m`, account `school`) opened the first ever paid period, so `early_days = 0` by construction with no previous term. The measure is defined; the cohort is empty.

**S5 · Settlement timing (Q37, cash side — reported separately, never mixed into S2).**
- Cash is recognised on the settlement/confirmation date; the renewal rate uses the scheduled due window. The two are separate columns of the same row.
- Today the single payment carries `provider = NULL` and `received_account = school`, i.e. settlement evidence is a manual admin confirmation. **Data gap** — flagged, does not gate S2.

**S6 · Access exceptions.**
- Count of active paid periods where any capability required by their paid tier returns `false`.
- Today: **0** (4/4 basic capabilities allowed). Any value above zero **freezes promotion** (§4).

## 4. Rollout freeze rule and recheck dates

- **Freeze:** no wider membership promotion while S6 > 0, or while a payment sits without its correct access (Q28/Q38: one complete window must show net cash, renewal rate, upgrade rate and access exceptions before widening).
- Recheck **2026-12-26** — d7 arms for period 29: first live reminder opportunity; re-run the census script, watch the journal row appear.
- Recheck **2027-01-06** — after `grace_until` 2027-01-05: S2 becomes decidable (numerator 0 or 1), S4/S5 populated for the first time.
- A zero-due result would be valid with a recheck date; today it is not the case — one paid term is pending, surface B is the zero (0 live windows of 348).

## 5. Checks

| Check | Command | Result |
|---|---|---|
| Candidate selection, positive + negative | `php artisan test tests/Feature/Membership/RenewalRemindersTest.php` | **12 passed / 46 assertions** (forever window never reminded · cancelled excluded · renewed window restarts · no-channel reported) |
| Entitlement ladder | `php artisan test ClubEntitlementAccessTest MembershipTierTest LadderV2Test ThreeTierOfferAccessBoundaryTest` | 25 passed, 1 failed — `club member opens a shelf course without being in its group` dies on local **PHP 8.6** with a framework `ArraySessionHandler::validateId()` PHP-9.0 deprecation; prod runs PHP 8.3.35. Environment artefact, not membership logic (residual). |
| Live dry-run | `php artisan membership:renewal-reminders` (prod, no `--send`) | 0 stages, 0 dedup, 0 no-channel |
| Independent logic check | raw SQL path (`mysql` client, no Eloquent scopes) recomputed 14 headline numbers | identical: 25 rows / 7 active / 1 paid active / 348 windows / 0 live / 1 forever / 0 journal / 1 club payment / 9 active tariffs / club 1m 2 000 ₽ / basic 1m 1 000 ₽ |
| Script health | `php -l tools/h8806_membership_window_census.php`, then full run on prod | clean; output is §0–§3 verbatim |

A different-family verifier for this receipt is a residual (GTD), not claimed here —
the independent check above is a second computation path, not a second agent.

## 6. Prior answers, rejected approaches, open dependencies

- **Consumed, not rebuilt:** [`REPORT_H5823_RENEWAL_REMINDERS_04-10-2026.md`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/REPORT_H5823_RENEWAL_REMINDERS_04-10-2026.md) + `membership:renewal-reminders` (two-surface selection, dedup journal, dry-run-by-default) — reused as-is.
- **[`REUSE_INDEX.md`](https://github.com/gasyoun/Uprava/blob/main/REUSE_INDEX.md) §1/§4 checked:** no membership/commerce asset or hub row exists (the index is Sanskrit-materials oriented) — the reusable surface is the repo's own command plus this census script; absence is reported rather than a new catalogue. This repo's `FINDINGS.md` has no membership rows.
- **Rejected:** deriving the renewal rate from `payments` alone — it drops the free-grant denominator and merges two axes into one ratio.
- **Rejected:** counting `standard`/`professional` archive subscribers in the upgrade denominator — separate axis, rank tie with `club` would double-count.
- **Rejected:** reading the `membership_access_verdicts` journal as the access-exception source — its 4 541 rows are `shadow`-mode simulations (recording gate), not live denials.
- **Open:** cohort of 1 paid member — S2 has no statistical power before 2027-01-06; any conclusion is directional.
- **Open:** settlement date source (`provider = NULL`) — S5 unmeasurable until provider/bank fields populate.
- **Open:** `top` is advertised by ladder-v2 label «Премиум» while unpurchasable; must not be sold or promised until its own go/no-go.

_Dr. Mārcis Gasūns_
