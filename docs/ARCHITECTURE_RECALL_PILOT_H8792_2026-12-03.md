# Архитектура: пилот «понимание в контексте через неделю» — Nala XII.4–7 (H8792)

_Created: 03-12-2026 · Last updated: 03-12-2026_

Исполнение handoff [H8792](https://github.com/gasyoun/Uprava/blob/main/handoffs/H8792-DeepSeek_Systema-Sanscriticum_nala-recall-baseline_03.12.26.md)
по подтверждённым спецификациям:

- `Documents/Наль — глава 12, шлоки 4–7.md` — текст, деванагари, разбор.
- `Documents/Systema student learning baseline pilot 2026-12-03.md` — определение мер и отчётности.

Пилот проверяет один учебный исход: **ученик через неделю после сохранения слова объясняет его
смысл в исходном предложении**. Это не эксперимент с отсроченным повторением: группа одна,
сравнения нет, отчёт описательный.

## 1. Что переиспользовано (prior art, не построено заново)

| Нужно | Взято | Где |
|---|---|---|
| Доступ к курсу | `CourseCohortEntitlement::hasEntitlement()` — реальный оплаченный платёж + per-course deploy switch | `app/Support/CourseCohortEntitlement.php` |
| Ридер | `reading_pack_v1` partial, `CourseReadingPacks`, маршруты `/dvaram/reading/kurs/{course}/{slug}` | `resources/views/reading/partials/pack.blade.php`, `ReadingPackController` (демо и «Старт чтения»), `CourseReadingPackController` (курсы) |
| Сохранение слова | частная колода `StartChteniyaSrsDeck` (pack\|lemma_slp1, дедуп), позиции sentence/token, серверный разбор | `app/Services/Reading/ReadingWordCollector.php`, `app/Support/StartChteniyaSrsDeck.php` |
| SRS-карточки | существующие `srs_cards` / `srs_review_states`; второй планировщик не создавался | `app/Models/SrsCard.php` |
| Учительский гейт | `RoleGate::seesTeacherSurfaces()` (admin-like) + собственный преподаватель курса по `courses.teacher_id` | `app/Support/RoleGate.php` |
| Телеметрия чтения | `activity_events`, тип `recall.reader` (append-only, без ПД) | `app/Models/ActivityEvent.php` |

Отвергнуто и почему:

- **добавить пакет в курс `nalopakhyana`** — пакеты этого курса подписаны «Махабхарата 3.50», а
  соответствие курсового отрывка этому месту **не установлено** (подтверждённая спецификация).
  Поэтому заведён отдельный ключ `nala-reading` и отдельный файл пакета;
- **второй SRS-планировщик под проверку** — проверка не является повторением карточки: у неё
  свой срок (7 дней от сохранения), свой первый ответ и своя учительская оценка;
- **автоматическая оценка свободного ответа** — спецификация требует, чтобы смысл оценивал
  преподаватель; скоринг только `correct`/`incorrect` руками.

## 2. Пакет

`resources/data/nala_course/nala-12-4-7.json` — 4 стиха (XII.4–7), 51 слово. Каждый токен несёт
`form/lemma/slp1/morph/gloss/gloss_ru`; каждый стих — `deva` (деванагари по исходному листу) и
`text` (IAST в сандхи). Файл **не** входит в kosha-фриз `resources/data/nala_subhashita/` и не
меняет его sha256-пины. В `provenance.mbh_3_50_correspondence` записано `not established`.

## 3. Данные

`recall_prompts` (миграция `2026_12_03_000001`):

- ключ `(user_id, pack_slug, sentence_index, token_index)` — один промпт на сохранённое слово;
  он же защита от повторной отправки формы сохранения;
- `saved_at`, `due_at = saved_at + config('recall_pilot.due_days')` (7);
- `first_answered_at`, `first_answer` — первый ответ, неизменяемый;
- `score` (`correct`/`incorrect`), `scored_by`, `scored_at` — учительская оценка.

Промпт создаётся **в одной транзакции** с карточкой SRS и только когда карточка реально создана
(дубль карточки → дубля промпта нет).

## 4. Границы и поведение

- **Изоляция.** Все ученические выборки — `WHERE user_id = <актор>`; чужой id промпта → 404.
  Учительская очередь — только для admin-like или преподавателя этого курса, иначе 403.
- **Срок.** Сравнение включающее: в момент `due_at` проверка уже открыта; за секунду до — нет.
  До срока промпт виден в списке «Ждут своего срока» с датой, формы ответа нет.
- **Повтор.** Повторная отправка возвращает `already_answered` и **не перезаписывает** первый
  ответ (транзакция + `lockForUpdate`), поэтому «первые ответы» в отчёте нельзя накрутить.
- **Гейты.** Гость → `/login`; не-покупатель → 404; выключенный курс → 404; курс включён, но не
  указан в `recall_pilot.courses` → ридер read-only, recall 404.

## 5. Отчёт

`App\Services\Recall\RecallPilotReport` — единственный вычислитель; его же рендерит учительская
страница `/dvaram/reading/kurs/{course}/recall/review` и печатает
`php artisan recall-pilot:report nala-reading`.

| Показатель | Числитель | Знаменатель |
|---|---|---|
| Сохранение | уникальные ученики с ≥1 промптом | уникальные ученики, открывшие пакет (`recall.reader`) или сохранившие слово |
| Возврат | уникальные ученики с ≥1 первым ответом | уникальные ученики, у которых был срок |
| Понимание в контексте | первые ответы со `score=correct` | первые ответы |

Промпты без ответа к сроку — отдельное число. Нулевой знаменатель → прочерк, не «0 %».

## 6. Активация (не выполнялась)

Пилот выключен по умолчанию:

1. `NALA_READING_COHORT_ENABLED=true` + `NALA_READING_COURSE_SLUG=<slug реального курса>` — открывает
   ридер курса;
2. `RECALL_PILOT_COURSES=nala-reading` (дефолт) — открывает сохранение и проверку для этого ключа;
3. `php artisan migrate --force` — таблица `recall_prompts`.

Ни деплоя, ни сообщений, ни включения курса в этом handoff не было: только код, пакет и тесты.

## 7. Проверки

```bash
php artisan test tests/Feature/RecallPilot/            # 10 тестов
php artisan test tests/Feature/ReadingPackTest.php tests/Feature/CourseCohort/CourseReadingPackTest.php
php artisan test tests/Feature/StartChteniya/
php vendor/bin/pint --dirty --test
```

Результаты прогонов — в отчёте исполнителя H8792 и в `.ai_state.md`.

## 8. Остатки

- Реальный курс «Сказание о Нале» в проде не сопоставлен с ключом `nala-reading` — это ops-шаг
  человека (env + Course row), не код.
- Соответствие пакета «Махабхарата 3.50» курсовому отрывку по-прежнему не установлено; если оно
  когда-нибудь будет доказано, пакеты можно свести отдельным решением, но не молча.

_Dr. Mārcis Gasūns_
