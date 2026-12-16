# Архитектура: школа-агенты, департамент C «Учебные операции» — фаза-1 (H8730, residual H6103)

_Created: 01-12-2026 · Last updated: 01-12-2026_

Исполнение handoff [H8730](https://github.com/gasyoun/Uprava/blob/main/handoffs/H8730-OxAlpha_Systema-Sanscriticum_school-agents-dept-c-learning-ops_01.12.26.md) (residual split от [H6103](https://github.com/gasyoun/Uprava/blob/main/handoffs/H6103-OxAlpha_Systema-Sanscriticum_school-agents-dept-c-learning-ops_05.10.26.md)), эпик [E026](https://github.com/gasyoun/Uprava/blob/main/handoffs/epics/E026-Uprava_school-agents-program_05.10.26.md). Сестринские контуры: [A — маркетинг](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/ARCHITECTURE_SCHOOL_AGENTS_DEPT_A_MARKETING_PHASE1_H6100_2026-11-07.md), [B — продажи и онбординг](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/ARCHITECTURE_SCHOOL_AGENTS_DEPT_B_SALES_ONBOARDING_PHASE1_H6101_2026-11-24.md), [D — проверка и фидбек](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/ARCHITECTURE_SCHOOL_AGENTS_DEPT_D_CHECKING_FEEDBACK_PHASE1_H6105_2026-11-24.md), [I — платформа и SRE](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/ARCHITECTURE_SCHOOL_AGENTS_DEPT_I_PLATFORM_SRE_PHASE1_H6111_2026-11-25.md).

Ростеры и решения:

- [Ростер v1, роли C23–C34](https://github.com/gasyoun/Uprava/blob/main/docs/FLEET_SCHOOL_AGENTS_92_ROSTER_GRILL_04-10-2026.md), раздел «C. Учебные операции (12)».
- [Ростер v2, волны и гейты](https://github.com/gasyoun/Uprava/blob/main/docs/FLEET_SCHOOL_AGENTS_92_ROSTER_V2_2026-10-05.md).
- [Диспозиция 92 ID, строки 23–34](https://github.com/gasyoun/Uprava/blob/main/reports/SCHOOL_AGENTS_92ID_DISPOSITION_2026-10-05.md).
- [Карта read-only поверхностей W2](https://github.com/gasyoun/Uprava/blob/main/docs/SCHOOL_AGENTS_W2_READONLY_SURFACE_2026-10-05.md).
- Инвариант H6084: ничего из ростера не пишет в прод школы без гейта волны.

## 1. Вердикт фазы-1, квота (Q2), расхождение PR #4499 и errata H6142

Ростер v2 §«Волны»: кандидаты фазы-1 — блок B+C+D (32 роли) на квоту 25; департамент C входит в неё целиком:

- **C23 `schedule-keeper`** — **W1**, реализация ребёнка [H6187](https://github.com/gasyoun/Uprava/blob/main/handoffs/archive/H6187-GLM_Systema-Sanscriticum_hermes-w1-schedule-role23_06.10.26.md) ([PR #3178](https://github.com/gasyoun/Systema-Sanscriticum/pull/3178) merged: `ScheduleKeeperService.php` + `ScheduleKeeperTest.php`, флаг `hermes_schedule_keeper` OFF по умолчанию). Evidence ребёнка принимается без повторной реализации.
- **C24–C34** (`teacher-dispatcher` 24, `attendance-tracker` 25, `room-steward` 26, `deadline-butler` 27, `progress-tracker` 28, `homework-dispatcher` 29, `certificate-issuer` 30, `cohort-registrar` 31, `make-up-agent` 32, `classroom-supply` 33, `exam-session-agent` 34) — **W2 / подготовка**: 0 прод-записей, 0 флагов запуска, 0 планировщиков до гейта волны `H6084` и прохождения выхода W1 (2 недели без Sev-инцидентов + доказанное снижение нагрузки).
- **Расхождение PR #4499 (`config/school_role_quota.php`):** [PR #4499](https://github.com/gasyoun/Systema-Sanscriticum/pull/4499) под заголовком H6103 добавил в `allowances` 5 не-C ролей W1 (IDs 13, 19, 85, 20, 65 = 12 единиц из 25) при `enabled=false` и **пропустил ID 23 `schedule-keeper`**. До включения квотной машины ID 23 должен быть дозаведён в `allowances` отдельным решением.
- **Errata H6142:** метка v2 W1 «C34» (`access-provisioner`) — ошибочный адрес; канонический ID `access-provisioner` = **85** (департамент I, `H6111`/`H6189`). Канонический **ID 34 `exam-session-agent`** остаётся в департаменте C / W2 (`SCHOOL_AGENTS_W2_READONLY_SURFACE_2026-10-05.md`).

## 2. Роли C (IDs 23–34) и estate-поверхности (prior art — не строить заново)

| ID | Роль | Тип / Профиль | Волна | Класс данных и read-only поверхность (prior art) |
|---|---|---|---|---|
| 23 | `schedule-keeper` | ⚙️ ОП | W1 | H6187 ([PR #3178](https://github.com/gasyoun/Systema-Sanscriticum/pull/3178)): `app/Services/Support/ScheduleKeeper/ScheduleKeeperService.php`, `tests/Feature/Support/ScheduleKeeperTest.php`; `schedules`, `groups`, `group_user`, `users`; флаг `hermes_schedule_keeper` OFF |
| 24 | `teacher-dispatcher` | 🧠 ОП | W2 | K1: `teachers`, `course_teacher`, `schedules`, `groups`, `vacation_quorum_polls` (контакты маскировать до LLM) |
| 25 | `attendance-tracker` | ⚙️ ОП | W2 | K2: `lesson_user`, `lesson_views`, `activity_events`, `schedules`, `groups` (агрегаты по группам; красные флаги в дайджест) |
| 26 | `room-steward` | ⚙️ ОП | W2 | K2: `lesson_access_grants`, `course_access_windows`, `membership_access_verdicts`, `schedules`, `zapisi_class_schedules` (читать вердикты, не выдавать доступ) |
| 27 | `deadline-butler` | ⚙️ ОП | W2 | K2: `homework`, `lessons`, `course_blocks`, `lesson_user`, `scheduled_reminders`, `reminder_suggestions` |
| 28 | `progress-tracker` | ⚙️ ОП | W2 | K2: `lesson_user`, `lesson_views`, `external_learning_progress`, `cabinet_mastery_attempts`, `goals`, `goal_checkins` (недельные агрегаты куратору) |
| 29 | `homework-dispatcher` | ⚙️ ОП | W2 | K4: `homework`, `course_material_submissions`, `course_materials`, `lessons` (контент студента → Q5 маскинг до любого LLM) |
| 30 | `certificate-issuer` | ⚙️ ОП | W2 | K2: `certificates`, `certificate_milestones`, `courses`, `course_group`, `users` (шаблон Charis; LLM не требуется) |
| 31 | `cohort-registrar` | ⚙️ ОП | W2 | K2: `course_waitlist_items`, `waitlist_entries`, `waitlist_votes`, `waitlist_outreaches`, `course_interest_requests`, `groups`, `course_group` |
| 32 | `make-up-agent` | ⚙️ ОП | W2 | K2: `schedules`, `lesson_user`, `groups`, `zapisi_class_schedules` (подтверждения слотов через Q3) |
| 33 | `classroom-supply` | 🧠 УЧ | W2 | K0+K1: `lessons`, `course_blocks`, `course_materials`, `teaching_glossary`, `dictionaries` (контент урока за 24 ч до занятия) |
| 34 | `exam-session-agent` | ⚙️ УЧ | W2 | K2: `exam_scores`, `lessons`, `course_group`, `users` (таймеры/сбор без автоматических обвинений в списывании) |

## 3. Гейто-упаковка (Q3–Q9, Q13, Q4) для C

| Гейт | Правило | Применение в фазе-1 (C23–C34) |
|---|---|---|
| Q3 запись в прод | suggester: агент готовит — человек отправляет; 30 дней human-send | **0 прод-писем до гейта волны** (`H6084`). Все черновики C23–C34 идут через [H6183](https://github.com/gasyoun/Uprava/blob/main/handoffs/H6183-GLM_Systema-Sanscriticum_hermes-tg-web-human-send-evidence_06.10.26.md) (`hermes_human_send` OFF). `ScheduleKeeperService` (ID 23) возвращает только черновик без автоотправки |
| Q5 pii-guard | фаза 0: маскинг до любого LLM-вызова (152-ФЗ, H2641) | Обязательная обёртка `SupportStudentPiiMasker.php` ([H6144](https://github.com/gasyoun/Uprava/blob/main/handoffs/archive/H6144-GLM_Systema-Sanscriticum_hermes-pii-masker_06.10.26.md) + [H6182](https://github.com/gasyoun/Uprava/blob/main/handoffs/archive/H6182-GLM_Systema-Sanscriticum_hermes-school-llm-boundary-pii-proof_06.10.26.md)), включая **K4 маскинг домашек** для ID 29 `homework-dispatcher`. До запуска W2 закрыть шов `SupportDmLlmReplyComposer` по вердикту H6140 |
| Q6 скидки | полный запрет автономии, решает MG | Нулевая скидочная/финансовая автономия для всех 12 ролей C |
| Q7 токены | killgate H5867/H6173 + квотная машина H6174 | Для 🧠 ролей (C24 `teacher-dispatcher`, C33 `classroom-supply`) и будущих LLM-обёрток: [H6173](https://github.com/gasyoun/Uprava/blob/main/handoffs/archive/H6173-GLM_Uprava_hermes-task-killgate-integration-proof_06.10.26.md) + `config/school_role_quota.php` ([H6174](https://github.com/gasyoun/Uprava/blob/main/handoffs/archive/H6174-GLM_Systema-Sanscriticum_hermes-school-role-quota-enforcement_06.10.26.md), `enabled=false`, `paid_fallback=false`) |
| Q8 учебка | golden-наборы + выборка MG | [H6181](https://github.com/gasyoun/Uprava/blob/main/handoffs/archive/H6181-GLM_Systema-Sanscriticum_hermes-w1-synthetic-golden-cases_06.10.26.md) покрывает только W1 (включая `role_23_schedule_keeper.json`) и не заменяет D/J-наборы учебки; для W2 (вкл. C33/C34) golden-наборы собираются к своей волне |
| Q9 голос | tone-гайд + редколлегия скиллов (`pishi`, `sokratil`); `litredaktor` отменён | Все исходящие черновики (C23, C27 `deadline-butler`, C31, C32) проходят tone-гайд и редколлегию до human-send |
| Q13 KPI | скорость первого ответа + доля закрытых без человека, NPS | Замеряет [H6120](https://github.com/gasyoun/Uprava/blob/main/handoffs/H6120-GLM_Uprava_school-agents-90-day-measurement_05.10.26.md); роли сами не самоотчитываются |
| Q4 канал | TG + веб сразу | Черновики в TG + web-очередь через `H6183` |

## 4. Карта переиспользования и границы

- **Принятые результаты детей (без дублирования):** `H6187` (`ScheduleKeeperService.php` + `ScheduleKeeperTest.php`, [PR #3178](https://github.com/gasyoun/Systema-Sanscriticum/pull/3178)) для ID 23; общие слои `H6173` (killgate), `H6174` (квотная машина), `H6144`+`H6182` (PII-guard), `H6183` (human-send), `H6181` (golden W1), `H6190` (shared routing layer).
- **Границы:** `H6176`–`H6180` и `H6191` закрыты на согласование границ с claimed `H6120` (90-дневное владение не переносится); C-роли не наследуют `msi-online`; C26 `room-steward` только читает вердикты доступа и не выдаёт доступы; C34 `exam-session-agent` не выносит автоматических обвинений в списывании.

## 5. Нулевой прод-след фазы-1 (центза `origin/main` от 01-12-2026)

- `hermes_schedule_keeper` (`config/features.php:2197`): default `false` (`env('HERMES_SCHEDULE_KEEPER', false)`).
- Флаги запуска для IDs 24–34 (`teacher_dispatcher`, `attendance_tracker`, `room_steward`, `deadline_butler`, `progress_tracker`, `homework_dispatcher`, `certificate_issuer`, `cohort_registrar`, `make_up_agent`, `classroom_supply`, `exam_session_agent`) в `config/features.php`: **0**.
- `config/school_role_quota.php`: `enabled => (bool) env('SCHOOL_ROLE_QUOTA_ENABLED', false)` (`false` по умолчанию); в `allowances` из PR #4499 5 не-C ролей (12 единиц), ID 23 отсутствует.
- Новых планировщиков, LLM-вызовов и исходящих прод-сообщений: **0**.
- **Unmerged salvage WIP:** на ветке `origin/salvage/Systema-Sanscriticum-h6103-drain` (`f8007a71`) зафиксирован невлитый WIP (`DeadlineButlerService.php`, `ProgressTrackerService.php`, `config/school_learning_ops.php` и др.) — учитывается исключительно как невлитая/неверифицированная ссылка, в `origin/main` отсутствует.

## Evidence (фаза-1)

- [x] Документ `docs/ARCHITECTURE_SCHOOL_AGENTS_DEPT_C_LEARNING_OPS_PHASE1_H8730_2026-12-01.md` — 12/12 ролей C (IDs 23–34) в паритете с `FLEET_SCHOOL_AGENTS_92_ROSTER_GRILL_04-10-2026.md` §C и `SCHOOL_AGENTS_92ID_DISPOSITION_2026-10-05.md`.
- [x] Центза `origin/main`: `hermes_schedule_keeper` default `false` (`config/features.php:2197`), 0 флагов для IDs 24–34, `school_role_quota.enabled=false`, 0 прод-записей/исходящих.
- [x] Реконсиляция `H6187` (`PR #3178`), `H6142` (C34→85 vs ID 34), `PR #4499` (5 не-C ролей, пропуск ID 23) и salvage `f8007a71`.

## Delivery (five fields)

- **Changed:** `docs/ARCHITECTURE_SCHOOL_AGENTS_DEPT_C_LEARNING_OPS_PHASE1_H8730_2026-12-01.md` (1 новый doc-файл); код, флаги и планировщики не тронуты.
- **Unchanged:** `ScheduleKeeperService` (ID 23, `H6187`) принят без дублирования; IDs 24–34 в подготовке; прод-след 0.
- **Checks:** `git grep` по `config/features.php` (`hermes_schedule_keeper` default `false`, 0 флагов 24–34); `config/school_role_quota.php` (`enabled=false`); паритет 12/12 ролей (IDs 23–34) PASS.
- **Risks:** пропуск ID 23 в `config/school_role_quota.php` (`allowances` из PR #4499) и незакрытый шов `SupportDmLlmReplyComposer` (H6140) блокируют реальное включение W1/W2 до их устранения; зафиксированы явно.
- **Inspect:** этот документ; `git diff --stat origin/main..HEAD` (1 файл).

_Гасунс_ · H8730 (residual H6103) · Gemini (Gemini 4 Hydrogen)
