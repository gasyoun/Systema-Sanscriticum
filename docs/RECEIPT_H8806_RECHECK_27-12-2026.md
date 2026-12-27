# H8806 — recheck 27-12-2026: окно живое, d7 отстрелял, трёхплановый контур включён

_Created: 27-12-2026 · Last updated: 27-12-2026_

_Handoff: [H8806](https://github.com/gasyoun/Uprava/blob/main/handoffs/H8806-DeepSeek_Systema-Sanscriticum_december-membership-window-preflight_04.12.26.md) · Base receipt: [RECEIPT_H8806_MEMBERSHIP_RENEWAL_WINDOW_06-12-2026](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/RECEIPT_H8806_MEMBERSHIP_RENEWAL_WINDOW_06-12-2026.md) (PR #4665) · Package: [IMPLEMENTATION_PORTFOLIO_DECEMBER_2026 §Systema membership and reactivation](https://github.com/gasyoun/Uprava/blob/main/docs/IMPLEMENTATION_PORTFOLIO_DECEMBER_2026.md) · Contour: [MEMBERSHIP_THREE_TIER_RECORDING_GATE_2026](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/MEMBERSHIP_THREE_TIER_RECORDING_GATE_2026.md) · Revenue owner: [ROADMAP_SYSTEMA_SAMSKRTE_TIER0_2026_2027](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/ROADMAP_SYSTEMA_SAMSKRTE_TIER0_2026_2027.md) Wave 4._

Read-only recheck on the base receipt's first recheck date (26-12; run 27-12 05:10–05:16 МСК).
**Ничего не отправлено, не списано, не переклассифицировано этим проходом** — d7-письма в
журнале отправил штатный прод-планировщик (10:20 МСК), dry-run ниже без `--send`.

## 0. Pins — дельта к 06-12

| Pin | 06-12 | 27-12 |
|---|---|---|
| Prod revision | `587ec258` | `86207e3a2` (= tip `origin/main`; включает фиксы ядра `9e00b87ef` Арий-allowlist и `df0ada966` legacy-basic library) |
| Runtime | Laravel 13.44.1 | Laravel 13.49.0 · PHP 8.3.35 · config cached · Europe/Moscow |
| `features.membership_top` | 0 | **1** (с 08-12; первый offer-платёж 08-12 18:31) |
| `features.membership_three_tier_offer` | 0 | **1** (H8790-контур; `.env` 08-12 15:10 МСК, [PR #4714](https://github.com/gasyoun/Systema-Sanscriticum/pull/4714)) |
| `features.club_membership` / `membership_renewal_reminders` | 1 / 1 | 1 / 1 |
| `features.membership_advanced_features` | 0 | 0 (basic-капы несёт лестница v2, active) |
| `membership.capabilities` | 12 | **14** (новые club-капы `lesson_first_concordance`, `open_lessons`) |
| `access_window.enabled_course_ids` | `[327,336,396]` | без изменений |
| `membership.renewal_stages` | `{"d7":7,"d3":3,"d0":0,"grace1":-1}` | без изменений |

Имена на витрине — из контура трёх планов (`ThreeTierOffer::labelsOver`): **«Чандала» (free) / «Шикша» (club) / «Арий» (top)**; статические labels лестницы v2 («Максимальный/Премиум») на витрину с включённым контуром не выходят — дрейфа имён нет (карточка кабинета берёт `labelsOver`, [PR #4719](https://github.com/gasyoun/Systema-Sanscriticum/pull/4719)).

## 1. Ценз окна — дельта

### Surface A — `club_memberships`

| Measure | 06-12 | 27-12 |
|---|---|---|
| Rows all-time | 25 | **36** |
| Active now | 7 (free 6, basic 1) | **14** (free 3, basic 1, club 10) |
| Paid periods | 1 | **11** |

Все 11 платных периодов (row-level, как в базовом receipt):

| Period | Tier | Источник | Ends | `grace_until` | Дней | Платёж |
|---|---|---|---|---|---|---|
| 29 | basic «Оптимальный» | payment | 2027-01-02 23:18 | 2027-01-05 | 6 | 1 000 ₽ (02-12) |
| 31 | club «Шикша» | offer_payment | 2027-01-08 18:31 | 2027-01-11 | 12 | 2 000 ₽ (08-12) |
| 73 | club «Шикша» | offer_payment | 2027-01-17 20:54 | 2027-01-20 | 21 | **1 900 ₽** (17-12; оффер −5% к тарифу 2 000) |
| 74–81 (×8) | club «Шикша» | promo_trial | **2026-12-30 00:00** | **= ends_at (грейса нет)** | 3 | 0 ₽ (акция 23-12) |

Ключевое изменение окна: **8 промо-триалов «Шикша» истекают дружной датой 30-12 без grace-дня** —
первая массовая дью-волна контура; их продление = первый сигнал удержания воронки (S2-вердикты 31-12).

### Surface B — `course_access_windows` (scope `[327,336,396]`)

Без изменений: 348 строк, **0 живых окон**, 1 forever. Мёртвая поверхность остаётся мёртвой
третий ценз подряд (находка [H5823](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/REPORT_H5823_RENEWAL_REMINDERS_04-10-2026.md) держится).

## 2. Reminder-последовательность — первое живое срабатывание

Журнал `membership_renewal_reminders`, все 8 строк (row-level):

| id | subject | stage | period ends | Каналы | sent_at |
|---|---|---|---|---|---|
| 1–7 | 74–80 | d7 | 2026-12-30 | tg+email ×3, email ×4 | 2026-12-23 10:20:18–20 |
| 8 | **29** | **d7** | 2027-01-02 | **vk+email** | **2026-12-26 10:20:16** |

- Базовый receipt §1 предсказал «d7 вооружается 26-12 для period 29» — журнал подтверждает:
  **первое в истории продукта напоминание реальному платному члену ушло ровно в предсказанную дату.**
- Period 81 (промо-триал): каналов нет вовсе — в журнал не попадает, не напоминается,
  **истечёт молча 30-12** (dry-run честно показывает «нет каналов» на d7+d3). Объяснённый не-дефект;
  канал для него появится только с контактом студента.
- Dry-run 27-12 05:10 МСК (без `--send`): кандидатов d3 — 8 (74–80 с каналами; 81 без), дедуп-пропусков 8
  (зажурналированные d7), «без каналов» 2. **Сегодня в 10:20 МСК d3 уйдёт триалам 74–80.**
- Расписание дальше: d3 для 29 — 30-12; d0 триалов — 30-12; d0 для 29 — 02-01; grace1 (29) — 03-01;
  d0 для 31 — 08-01; d0 для 73 — 17-01.

## 3. Покупаемая сетка 27-12 — «единственное легальное поле апгрейда»

| План (витрина) | Ключ | 1 мес | 3 мес | 12 мес | Тарифы | Статус к 06-12 |
|---|---|---|---|---|---|---|
| Чандала | free | — | — | — | нет (30-дневный `/register`-грант) | n/a |
| **Шикша** | club | 2 000 ₽ | **6 000 ₽** (было 5 700) | **24 000 ₽** (было 20 400) | 5038/5039/5040 | активна, цены подняты |
| **Арий** | top | **5 000 ₽** | **15 000 ₽** | **60 000 ₽** | **5193/5194/5195 — новые** | **включён в продажу** |
| «в записи» Стандарт | standard | — | 5 500 ₽ | 20 000 ₽ | 5057/5058 | без изменений |
| «в записи» Профессионал | professional | — | — | 35 000 ₽ | 5059 | без изменений |
| ~~Оптимальный~~ | basic | ~~1 000 ₽~~ | ~~2 850 ₽~~ | ~~10 200 ₽~~ | 5097/5099 | **выведен из продажи** (inactive) |

Сверка с базовым receipt: `top` больше не «дважды неeligible» — флаг включён и тарифные строки есть,
право top теперь **продаётся**; `basic` — наоборот, продавать нечего.

## 4. Матрица доступа 27-12 — живые контроли (paid 11 = 1 basic + 10 club; free 3)

Резолвер `ClubEntitlement::allows()` на проде `86207e3a2` (ядро с фиксами `9e00b87ef`, `df0ada966`):

| Capability | Min tier | Paid allowed | Free allowed |
|---|---|---|---|
| enhanced_cabinet | basic | **11/11** | 0/3 |
| library | basic | **11/11** | 0/3 |
| standard_exercises | basic | **11/11** | 0/3 |
| benefits | basic | **11/11** | 0/3 |
| recordings | club | **0/11** | 0/3 |
| personalised_exercises | club | 10/11 | 0/3 |
| maximum_tooling | club | 10/11 | 0/3 |
| grammar_concordance | club | 10/11 | 0/3 |
| lesson_first_concordance | club | 10/11 | 0/3 |
| metodichki | club | 10/11 | 0/3 |
| open_lessons | club | 10/11 | 0/3 |
| private_archives | top | 0/11 | 0/3 |
| additive_samudra | top | 0/11 | 0/3 |
| teaching_glossary | top | 0/11 | 0/3 |

Чтение — четыре причины нулей/единиц, ни одна не дефект:

1. **Позитивный контроль:** платные открывают все четыре basic-капы 11/11 — включая legacy-basic члена
   (фикс `df0ada966` «library для живых legacy-Basic» виден на живых данных: library 11/11, не 10/11).
2. **Лестница (не исключение):** club-капы 10/11 — отказ ровно у basic-члена, ранг 10 < 20. Верно.
3. **By design:** `recordings` **0/11** — при включённом H8790-контуре записи ушли с ранга на **архивную ось**
   ([`ClubEntitlement.php`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Services/Membership/ClubEntitlement.php):
   «Арий» (top), архивные Standard/Professional или реально купленный курс с живым доступом; «Шикша»
   записи не даёт — «Шикша записей не открывает, архив только у „Ария"», [PR #4719](https://github.com/gasyoun/Systema-Sanscriticum/pull/4719)).
   Это **не S6-исключение**, а разделение осей; апсейл-путь Шикша → Арий продаётся (§3).
4. **Негативный контроль:** top-капы 0/11 — членов «Арий» пока ни одного; купленного top-права не существует,
   нарушать нечего. Свободная когорта 0/3 на basic-капах верно (ветка owned-shelf ADR-0018 п.5 жива в коде,
   просто ни один из трёх free не владеет записями — на 06-12 был 1/6, тот грант истёк).

**S6 (access-exceptions) = 0 → правило заморозки базового receipt §4 НЕ сработало; rollout продолжается.**

## 5. Scorecards S1–S6 — пересчёт знаменателей

- **S1 (все активные, Q25):** знаменатель **14** (paid 11 / free 3), отчёт сплитом `paid-renewal`/`free-regrant`.
- **S2 (дью-члены, Q29):** дью-сроков в окне **11** (8 триалов 30-12 без grace; 29 → 02-01, grace до 05-01;
  31 → 08-01, grace до 11-01; 73 → 17-01, grace до 20-01). Окно открыто → «0 of 11, window open»;
  первые вердикты — **31-12** по триалам, **06-01** по period 29.
- **S3 (апгрейды, Q26):** знаменатель **14** — все активные ниже высшего покупаемого ранга (top = 30;
  «Арий» теперь покупаемый, club-члены вошли в знаменатель как кандидаты апсейла). `standard`/`professional`
  по-прежнему вне (отдельная архивная ось, ранг-тай с club).
- **S4 (ранние оплаты, Q37):** 3 платежа, все `early_days = 0` по построению (первых покупок);
  когорта продлений пока пуста.
- **S5 (расчётные даты, Q37):** `provider = NULL` ×3 — разрыв доказательства расчёта сохраняется.
- **S6 (доступ-исключения):** **0** (п.4; denial `recordings` — ось, не исключение).

## 6. Checks

| Check | Command / источник | Result |
|---|---|---|
| Живой цензус | `php artisan tinker --execute="require 'tools/h8806_membership_window_census.php';"` на проде `86207e3a2` | §0–§5 дословно из вывода; скрипт не менялся с базового receipt (git log чист) |
| Независимая сверка | raw SQL (mysql, без Eloquent): club_rows 36 / active 14 / paid_active 11 / live_windows 0 / journal 8 / payments444 3 / active_tariffs 9 / top_tariffs 3 | **идентично** цензусу |
| Журнал row-level | SELECT * по `membership_renewal_reminders` (user_id исключён, 152-ФЗ) | §2 дословно |
| Тарифная сетка | SELECT по `tariffs` incl. inactive, course 444 | §3 дословно (12 строк, basic 3 — inactive) |
| Reminder-код | `git log 645801731..origin/main -- app/Console/Commands/MembershipRenewalReminders.php` | пусто — команда не менялась с зелёного прогона `RenewalRemindersTest` 12 passed (базовый §5) |
| Ядро entitlement | `git log` по `ClubEntitlement.php` с 06-12: `9e00b87ef`, `df0ada966`, `b0b6edf47`; ThreeTierOffer: фикс «Арий Скоро» откачен (`ba31c51c2` → revert `80eac8d8d`) | матрица §4 замерена на исправленном ядре живого прода |

## 7. Лестница recheck-дат (обновлённая)

- **27-12 10:20 МСК** — d3 уйдёт триалам 74–80 (штатный прогон; проверить журнал).
- **30-12** — d0 триалов (81 молча); d3 для period 29.
- **31-12** — первые S2-вердикты по триалам (продлились/нет) — первый сигнал удержания воронки.
- **06-01** — S2-вердикт по period 29 (после grace 05-01); вторая recheck-дата базового receipt.
- **12-01 / 21-01** — вердикты по 31 / 73.

## 8. Открытые пункты / needs-you

- **needs-you (Иван/MG, срочно к 02-01):** единственный «Оптимальный» (period 29) получил d7-напоминание
  (vk+email, 26-12), но его тариф выведен из продажи (§3) — same-tier продления нет, путь только апгрейд
  в «Шикшу»/«Арий». Пункт открыт с 08-12 в [.ai_state.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/.ai_state.md)
  (кнопка «Продлить» без его плана: прямая ссылка на чекаут basic / убрать кнопку / оставить). Данные:
  1 член, 1 000 ₽/мес, ends 02-01, grace до 05-01. Решение — за школой; агент не решает.
- **S5:** `provider = NULL` на всех трёх платежах — расчётное доказательство по-прежнему ручное (админ-подтверждение).
- **Period 81:** триал без единого канала — истечёт 30-12 молча; канал появится с контактом студента.
- **Мощность S2:** когорты по 1 и по 8 — вердикты направленные, не статистика.
- **Consumed, not rebuilt:** базовый receipt 06-12 + `tools/h8806_membership_window_census.php` (перепрогон, не переписывание);
  [H5823](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/REPORT_H5823_RENEWAL_REMINDERS_04-10-2026.md) (мёртвая поверхность B).
  Отклонённые подходы базового §6 действуют (denominator-blending, ось архивов, shadow-журнал).

_Dr. Mārcis Gasūns_
