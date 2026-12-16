# Репетиция январского платного пути 2027: заявка → вход → первый блок → доступ

_Created: 06-12-2026 · Last updated: 06-12-2026_

Квитанция по H8805: сквозная репетиция январского набора «Грамматика санскрита с нуля» на существующих фикстурах и чекауте. Заявка на точный январский интент → вход → заказ первого блока 8 000 ₽ → расчёт → доступ, с неэлигибельными контролями. Живое списание, публикация анонса, реклама и изменения прав не выполнялись — граница остановки соблюдена.

Контракт интента: [docs/JANUARY_2027_INTAKE.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/JANUARY_2027_INTAKE.md). Решение о составе портфеля: [PORTFOLIO_REVIEW_SYSTEMA_2026-12-02](https://github.com/gasyoun/Uprava/blob/main/docs/PORTFOLIO_REVIEW_SYSTEMA_2026-12-02.md), исполняющий пакет: [IMPLEMENTATION_PORTFOLIO_DECEMBER_2026 § Systema January payment and access](https://github.com/gasyoun/Uprava/blob/main/docs/IMPLEMENTATION_PORTFOLIO_DECEMBER_2026.md#systema-january-payment-and-access).

## 1. Закреплённые идентификаторы

| Что | Значение | Источник (пин) |
|---|---|---|
| Курс | slug `grammatika-gasuns-2026` | `database/seeders/GrammarGasuns2026Seeder.php` @ 61c60f0f |
| Слаг заявки (интент) | `grammatika-sanskrita-jan2027` | `config/upcoming_intakes.php` @ 61c60f0f |
| Оффер первого блока | `type=block`, `block_number=1`, цена 8 000 ₽, `is_active=true`, ключ доступа `block_1` | тот же сидер (`Tariff::updateOrCreate` по блокам 1–25, цена 8000) |
| Старт потока | 16 января 2027, 09:00 `Europe/Moscow`, далее по субботам 09:00 | `config/upcoming_intakes.php`, `docs/JANUARY_2027_INTAKE.md` |
| Истечение анонса/контекста заявки | 2027-01-16 09:00 МСК | `docs/JANUARY_2027_INTAKE.md` |
| Кампания `/ga/` | `grammatika-sanskrita-jan2027` → `https://t.me/samskrte_bot?start=wl_grammatika-sanskrita-jan2027` | `resources/tracked_links/zhdun.php` @ 61c60f0f |
| UTM кампании | `zhdun_share` / `bot_deeplink` / `zhdun_waitlist_evergreen` / `grammatika-sanskrita-jan2027` / `waitlist` | `resources/tracked_links/zhdun.php` |

Числовые `courses.id` / `course_waitlist_items.id` в базе присваиваются сидером и от окружения к окружению разные — пином служит слаг плюс коммит сидера, а не номер строки. Цены года (96 000 ₽ / 200 000 ₽) в репетиции не участвуют: путь репетируется на первом блоке, как требует контракт.

## 2. Прогон цепочки

`tests/Feature/January2027PaidPathStagingTest.php` (новый) собирает всю цепочку в одном сценарии на существующих фикстурах:

| Шаг | Действие | Наблюдаемое доказательство |
|---|---|---|
| 1 | `GET /k/grammatika-gasuns-2026` | Видны «16 января 2027», «По субботам в 09:00 (МСК, UTC+3)», «Подать заявку», `value="grammatika-sanskrita-jan2027"` |
| 2 | Гость `POST` заявки | Редирект на `login`; `waitlist_votes` = 0 — клик есть намерение, а не записанная заявка |
| 3 | Вход тем же человеком | Заявка дописана на точный `course_waitlist_item_id` интента |
| 4 | `POST` чекаута с тарифом блока 1 | Редирект на платёжную ссылку Точки (мок); `payments`: `status=pending`, `amount=8000`, `tariff=block_1`, `course_id` курса; ровно 1 исходящий запрос |
| 5 | До расчёта | Записи на курс нет — pending доступа не выдаёт |
| 6 | Расчёт (вебхук эмулирован `status=paid`) | `course_user`: статус «Записался» — доступ первого блока выдан |

Неэлигибельные контроли в том же файле:

| Контроль | Ожидание | Результат |
|---|---|---|
| Неактивный тариф блока 2 (`is_active=false`) через прямой `POST` | 404, ни одного платежа, ни одного запроса в Точку | выполнено |
| Оплаченный депозит 1 000 ₽ (`tariff=deposit`) | Доступа к первому блоку нет — депозит это бронь | выполнено |
| Ключ `/ga/grammatika-sanskrita-jan2027` | Точный дестинейшн и `utm_content` = слаг интента | выполнено |

## 3. Команды и результаты

Окружение репетиции: macOS, PHP 8.3.33 (см. §5 о локальном PHP 8.6), SQLite `:memory:` по `phpunit.xml`, база `61c60f0fdaa02a5e8ee6498bee02ea88a86d240b` (`origin/main`), Точка и почта замоканы, очередь `sync`.

```bash
php vendor/bin/phpunit --filter January2027PaidPathStagingTest
# Tests: 3, Assertions: 30 — OK

php vendor/bin/phpunit --filter 'UpcomingIntakeTest|WaitlistGuestVoteAfterLoginTest|CourseCardWaitlistTest|CourseCadenceMultiStreamTest|TrackedLinkCourseCardKeysTest|LeadUtmAttributionTest|InactiveTariffCheckoutTest|AutoEnrollOnPaymentTest|CourseAccessWindowTest|January2027PaidPathStagingTest'
# Tests: 82, Assertions: 520 — OK
```

Соседние наборы (без нового файла) прогонялись по одному и дали: `UpcomingIntakeTest` 7/7, `WaitlistGuestVoteAfterLoginTest` 6/6, `CourseCardWaitlistTest` 16/16, `CourseCadenceMultiStreamTest` 10/10, `TrackedLinkCourseCardKeysTest` 9/9, `LeadUtmAttributionTest` 4/4, `InactiveTariffCheckoutTest` 4/4, `AutoEnrollOnPaymentTest` 12/12, `Access/CourseAccessWindowTest` 11/11 — все зелёные, регрессий нет.

## 4. Независимая проверка

Проверяющий: GLM-5.3-Flash, read-only полоса (`lane-reviewer`), 06-12-2026; ветка `h8805-january-paid-path-staging`, база `61c60f0f` подтверждена по reflog.

| Проверка | Вердикт проверяющего | Что сделано |
|---|---|---|
| Утверждения теста доказывают заявленное (точный слаг на странице, гость без записи, вход дописывает заявку на точный интент, `pending` 8 000 ₽ `block_1`, доступ только после расчёта) | **CONFIRMED** на уровне утверждений: слаг — `January2027PaidPathStagingTest.php:119-124` через реальный `config/upcoming_intakes.php`; расчёт идёт тем же продовым путём `Payment::fireOnPaid` → `enrollInCourse` | принято без правок |
| Неэлигибельные контроли не вакуумны | **CONFIRMED**: неактивный тариф режется до создания платежа (`PaymentController.php:91-95`, `findOrFail` → 404); депозит реально проходит платёжный конвейер и уходит в `processDeposit()` с ранним выходом — регрессию «депозит открывает доступ» тест поймает | принято без правок |
| Пины идентификаторов @ `61c60f0f` | **CONFIRMED**: `config/upcoming_intakes.php` байт-идентичен в двух независимых клонах, слаги/цена/`zhdun` на тех же строках | принято без правок |
| Область изменений (нет рантайма) | было **PARTIAL** (у проверяющего не было shell) | закрыто исполнителем: `git show --stat 4d353e5` — ровно 4 файла (тест, квитанция, метадок, фрагмент журнала), 337 вставок, ни одной строки рантайма |
| Pint | было **BLOCKED** | закрыто исполнителем: `pint --test` → `passed` |
| Кеш результатов PHPUnit | **блокер**: `.phpunit.result.cache` содержал `defect 7` на `test_january_campaign_link_persists_the_exact_intake_slug`, что противоречило §3 | разобрано: PHPUnit сохраняет прежние дефекты между прогонами, а этот дефект — от первого, ещё красного прогона до правки ключа `tracked_links.links`. После удаления кеша обе команды §3 перезапущены на PHP 8.3: 3/3 (30 утверждений) и 82/82 (520 утверждений), `defects: []` |

Итог проверяющего: логика и область теста чистые, но квитанция не подтверждалась из-за кеша; после перепрогона и закрытия трёх пунктов — **CONFIRMED TO MERGE**.

Известное ограничение (нит проверяющего, принято как есть): тест собирает фикстуры сам и не запускает `GrammarGasuns2026Seeder`, поэтому дрейф между сидером и тестом этим файлом напрямую не ловится — частично перекрыт конфиг-зависимыми `UpcomingIntakeTest` и `TrackedLinkCourseCardKeysTest`. Если цена блока или слаг интента изменятся, обновлять и сидер, и тест, и эту квитанцию.

## 5. Окружение и оговорки

- **Локальный PHP 8.6 — артефакт, а не дефект.** На PHP 8.6.0 `UpcomingIntakeTest::test_january_offer_uses_exact_application_even_when_another_intake_was_created_first` падает с `500`: `Class Illuminate\Session\ArraySessionHandler ... is missing the validateId() method` — это `E_DEPRECATED` от фреймворка, который Laravel превращает в `ErrorException`. На PHP 8.3.33 тот же тест зелёный. Прогон репетиции фиксируется на PHP 8.3; для CI это не блокер, но локальный PHP 8.6 в этом репозитории пока не годится для feature-тестов с сессиями.
- **Production не затронут.** Точка замокана (`Http::fake`), вебхук эмулирован сменой статуса платежа, письма/очереди — `fake`. Ни одного живого списания, ни одной записи в прод-БД.
- **Заявка в проде не подавалась.** Контракт прямо отмечает: production user submission has not been performed.
- **Публикация анонса не выполнялась.** Анонс и раздел `#upcoming-intake` на главной остаются за ORS-FAQ-воркфлоу и требуют публичной проверки раздела.

## 6. Что осталось за границей (живое согласование)

Первый живой расчёт по январскому набору — единственный шаг, который репетиция намеренно не делает: он требует боевого ключа Точки, реального плательщика и решения владельца о запуске потока. Разблокировка: подтверждение старта набора 16-01-2027 и решение о включении анонса. Дата-триггер перепроверки — 2027-01-09 (неделя до старта): если состав офферов или расписание изменились, прогон повторить на актуальном `main`.

Откат: изменений в рантайме нет — репетиция добавляет только тест и эту квитанцию; откат = откат коммита, никаких миграций, тарифов, расписаний и прав не тронуто.

## 7. Атрибуция

Исполнитель: DeepSeek v4.1 Flash (openrouter/deepseek/deepseek-v4.1-flash), H8805, 06-12-2026.

_к.ф.н. М.Ю. Гасунс_
