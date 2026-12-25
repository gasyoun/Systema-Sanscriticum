_Created: 25-12-2026 · Last updated: 25-12-2026_

_Dr. Mārcis Gasūns_

# Activation packet — `kosha_reader` + `games_skill_drills` (2026-12-25)

H8974 (S-F2, [PLAN_SYSTEMA_CABINET_THREE_TIER_HYGIENE_2026-12.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/PLAN_SYSTEMA_CABINET_THREE_TIER_HYGIENE_2026-12.md)). **This handoff makes zero prod writes** — everything below is a read-only probe or a runbook for a separate human flip. The flag flip itself is a human step; the manual §14/§16/§17 alignment lands in the same PR as the flip.

Format follows the repo's own precedent: [PROD_ENABLE_START_CHTENIYA_FLAGS_2026-08-07.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/ops/PROD_ENABLE_START_CHTENIYA_FLAGS_2026-08-07.md). Uprava [REUSE_INDEX.md](https://github.com/gasyoun/Uprava/blob/main/REUSE_INDEX.md) §1/§4 and repo `FINDINGS.md` hold no other flag-activation asset (checked 25-12-2026); the 07-08-2026 ops doc is the cited prior art.

## 1. Probe evidence (read-only, timestamped)

Host `193.232.229.92` · app root `/var/www/html` · prod HEAD `7c38814cc` · config cache rebuilt 25-12-2026 12:00 (UTC file time).

| # | Probe | Command (rerunnable) | Result | Timestamp (UTC) |
|---|---|---|---|---|
| P1 | `kosha_reader` env | `grep '^KOSHA_READER=' /var/www/html/.env` | `KOSHA_READER=true` | 2026-12-25T12:06:30Z |
| P2 | `games_skill_drills` env | `grep '^GAMES_SKILL_DRILLS=' /var/www/html/.env` | **absent** → default `false` ([config/features.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/config/features.php) `'games_skill_drills' => (bool) env('GAMES_SKILL_DRILLS', false)`) | 2026-12-25T12:06:30Z |
| P3 | running config | `php artisan config:show features.kosha_reader` | **true** | 2026-12-25T12:06:30Z |
| P4 | running config | `php artisan config:show features.games_skill_drills` | **false** | 2026-12-25T12:06:30Z |
| P5 | public demo reader | `curl -s -o /dev/null -w '%{http_code}' https://samskrte.ru/reading/kosha-demo` | **200** | 2026-12-25T12:06:30Z |
| P6 | sandhi rules page | `curl … https://samskrte.ru/reading/sandhi` | **200** | 2026-12-25T12:06:30Z |
| P7 | cabinet drills | `curl … https://samskrte.ru/dvaram/skill-drills` | **404** — route unregistered while flag OFF (registration is `if (config('features.games_skill_drills'))`, [routes/web/03-student-cabinet.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/routes/web/03-student-cabinet.php)) | 2026-12-25T12:06:30Z |
| P8 | cabinet reader | `curl … https://samskrte.ru/dvaram/reading` | **302** (anonymous → login redirect; route is inside the `auth` middleware group) | 2026-12-25T12:06:30Z |
| P9 | storefront baseline | `curl … https://samskrte.ru/klub` | **200** | 2026-12-25T12:06:30Z |
| P10 | ladder v2 state | `php artisan tinker --execute="echo app(\App\Services\Membership\LadderV2::class)->active() ? 'LADDER_ACTIVE' : 'LADDER_INACTIVE';"` | `LADDER_ACTIVE` | 2026-12-25T12:07:36Z |
| P11 | /klub three-tier plans | `curl -s https://samskrte.ru/klub \| grep -o 'Чандала\|Шикша\|Арий' \| sort \| uniq -c` | 14/14/14 mentions — all three plans render | 2026-12-25T12:07:36Z |
| P12 | horizon | `php artisan horizon:status` | `Horizon is running` (supervisor: `horizon RUNNING`) | 2026-12-25T12:07:36Z |
| P13 | public drills shelf | `curl … https://samskrte.ru/skill-drills` | **404** — no standalone public route exists; §16's «тренажёры» capability is served **only** through the flag-gated cabinet route | 2026-12-25T12:06:30Z |

### Finding: the plan's premise is half stale

The [ROADMAP_SYSTEMA_2026-12.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/ROADMAP_SYSTEMA_2026-12.md) line «`kosha_reader` and `games_skill_drills` OFF (404 surfaces)» is **wrong for `kosha_reader`**: it was flipped ON on 07-08-2026 (P1, P3, P5, P6; record: [PROD_ENABLE_START_CHTENIYA_FLAGS_2026-08-07.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/ops/PROD_ENABLE_START_CHTENIYA_FLAGS_2026-08-07.md)) and is still ON. Consequences:

- **No env change is needed for the reader.** The public demo (`/reading/kosha-demo`) and `/reading/sandhi` are already live. The cabinet reader (`/dvaram/reading/…`) 404s for students because of `StartChteniyaCohort::hasEntitlement()` (paid cohort course 443), not because of the flag — [ReadingPackController](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Http/Controllers/ReadingPackController.php) checks both.
- **The only real flip is `GAMES_SKILL_DRILLS=true`.** Until it flips, §16's promise «стандартные тренажёры — возможности „Оптимального"» is served nowhere: the capability exists only behind the OFF flag (P7, P13), so paying «Оптимальный» subscribers get no drills surface at all.
- The reader sentence in manual §14 («на проде 01-12-2026 отдаёт 404») stays true **in effect** for students (entitlement 404), but its stated cause is the flag — fix the wording in the flip PR (§4 below), no env action.

## 2. Flip runbook (human step — not executed by this handoff)

**Pre-flip staleness guard (always run first):** re-run probes P1–P4; if `games_skill_drills` is already `true` or prod HEAD has moved past `7c38814cc` with flag changes, stop and re-read this packet against the new state.

```sh
ssh -o BatchMode=yes root@193.232.229.92
cd /var/www/html
grep '^GAMES_SKILL_DRILLS=' .env          # must be ABSENT (P2) before you proceed
cp -a .env .env.bak.h8974.$(date +%Y%m%d%H%M%S)
echo 'GAMES_SKILL_DRILLS=true' >> .env
php artisan config:cache                  # rebuilds bootstrap/cache/config.php; HTTP picks it up immediately
php artisan horizon:terminate             # workers hold old config in memory; supervisor restarts them
```

No app/FPM restart needed: `config:cache` is enough for HTTP; `horizon:terminate` covers queue workers (Horizon confirmed running, P12).

## 3. Post-flip probes (expected values)

| Probe | Expected after flip |
|---|---|
| `php artisan config:show features.games_skill_drills` | `true` |
| `curl -s -o /dev/null -w '%{http_code}' https://samskrte.ru/dvaram/skill-drills` | `302` (anonymous → login; route now registered) |
| Logged-in student with «Оптимальный»+ (`standard_exercises`) opens `/dvaram/skill-drills` | **200**, 6 drills render; «Тренажеры» appears in the sidebar ([layouts/student.blade.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/resources/views/layouts/student.blade.php) gate) and in the cabinet tour |
| Logged-in Free student opens `/dvaram/skill-drills` | `302` → `/klub/upgrade?from=exercises` ([StudentMiscConcerns::skillDrills](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Http/Controllers/Concerns/StudentMiscConcerns.php), LadderV2 active per P10) |
| `https://samskrte.ru/reading/kosha-demo`, `/reading/sandhi`, `/klub` | unchanged: 200 / 200 / 200 |

Optional full-surface sweep after the flip: `php artisan cabinet:probe` — **note it writes synthetic homework by design** (a prod write, out of this packet's zero-write fence); run it only as the human post-flip check, never as a pre-flip probe.

## 4. Manual sentences to flip at activation (same PR as the flag flip)

`docs/student-manual.md`, current text recorded pre-packet (25-12-2026):

1. **§14, bullet «Тренажёры»** (in «Два пункта, которых в сайдбаре нет…»):
   - Before: «**Тренажёры** (`student.skill-drills`) — флаг `games_skill_drills` на проде выключен, маршрут 404, хотя §16 относит тренажёры к «Оптимальному»: пока флаг OFF, платная возможность не отдаётся вовсе.»
   - After: «**Тренажёры** (`student.skill-drills`) — флаг `games_skill_drills`, пункт «Тренажеры» в сайдбаре (включён на проде <дата>). Бесплатному уровню вместо 403 — страница апгрейда (ADR-0018 п. 7).»
   - With this edit the bullet leaves the «нет в сайдбаре» list; the §14 table row «Тренажеры | `student.skill-drills` | флаг `games_skill_drills`» already matches and stays.
2. **§14, bullet «Ридер»** — cause fix, no env change:
   - Before: «**Ридер** (`/dvaram/reading`) — флаг `kosha_reader`, в меню не вынесен, на проде 01-12-2026 отдаёт 404; см. §17.»
   - After: «**Ридер** (`/dvaram/reading`) — флаг `kosha_reader` включён на проде с 07-08-2026, в меню не вынесен; без оплаченного когорты «Старт чтения» отдаёт 404 (гейт оплаты, не флага); см. §17.»
3. **§16, «Что закрыто без подписки»** — sentence stays verbatim (««Библиотека» записей (`/library`) и стандартные тренажёры (`/skill-drills`) — это возможности «Оптимального»») and becomes operative at flip; no text change required.
4. **§17, «Ридер»** — header already carries the flag name; at the flip PR update the «На проде 01-12-2026 …» status line to the entitlement-gated wording (mirror of item 2).

## 5. Rollback (ordered)

```sh
cd /var/www/html
cp -a .env.bak.h8974.<timestamp> .env     # restores GAMES_SKILL_DRILLS-absent state (or: set the line to false)
php artisan config:cache
php artisan horizon:terminate
php artisan config:show features.games_skill_drills   # must print false
curl -s -o /dev/null -w '%{http_code}' https://samskrte.ru/dvaram/skill-drills  # must be 404 (route unregistered again)
```

Rollback is lossless: the flag only registers a route, a sidebar item and a tour slide — no data, no money path ([StudentMiscConcerns::skillDrills](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Http/Controllers/Concerns/StudentMiscConcerns.php) serves a static curated list linking to existing free `/lila/…` drills).

## 6. Risks

- **Packet staleness** — flags/HEAD may move before the human flip; §2's staleness guard makes re-probing mandatory, timestamps in §1 anchor the recorded state.
- **Scope fence** — flipping the flag surfaces a paid capability («Оптимальный»); it changes no price, entitlement predicate, or `PaymentController` code. If `LadderV2` were deactivated before the flip, the capability gate would stop applying (controller checks `LadderV2::active()` first) — re-run P10 before flipping.
- **`kosha_reader` non-action** — the packet deliberately contains no step for it: it is ON, and «flipping» it again would be a no-op with audit noise.

## 7. Zero-prod-write attestation (H8974 fence)

Probes executed 25-12-2026: `grep .env` (P1, P2), `php artisan config:show` (P3, P4), `curl` HEAD-code reads (P5–P9, P11, P13), `php artisan tinker --execute="echo …"` read-only expression (P10), `php artisan horizon:status` + `supervisorctl status` (P12). No `.env` edit, no `config:cache`, no `cabinet:probe`, no tinker write, no flag change. The PR carrying this packet is docs-only.

_Dr. Mārcis Gasūns_
