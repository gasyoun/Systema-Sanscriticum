# H9174 — Доступ к материалу: кабинет, маршрут, API (матрица 8 × 3)

_Created: 28-12-2026 · Last updated: 28-12-2026_

_Доклад по handoff H9174 (сверка доступа к материалу). Только чтение кода, изолированные
тесты и фикстуры: сервис, платежи, выкладка не менялись._

## Итог

| Проверка | Ожидание | Факт | Статус |
|---|---|---|---|
| Матрица 8 × 3, флаг **выключен** (prod default) | все роли закрыты | все 8 ролей закрыты, включая действующую покупку | измерено локально, PASS |
| Матрица 8 × 3, флаг **включён** | открыта только нужная покупка | **не измерено** на машине запуска | INCONCLUSIVE — нужен прогон на Linux |
| Колонка API | N/A (маршрута нет) | маршрута выдачи в API нет; листинг файл не называет | N/A, исключено из PASS |
| Навигация после оплаты ≠ право на материал | отдельные вещи | код разделён; тест написан | тест не выполнен здесь (нужен POSIX) |

**Почему флаг-включённая матрица не измерена.** Политика перед отдачей файла проверяет
битовые маски каталога и файла (`0700`/`0600`) и вызывает `posix_geteuid()`. На машине
запуска (Windows, PHP 8.3.36) расширения `posix` нет, поэтому тест
`test_flag_on_matrix_eight_roles_by_cabinet_and_direct_route` честно пропускается
(`markTestSkipped`), а не выдаёт ложный 404 или 500 за «факт». Эти ячейки измеряет
прогон на Linux: CI этого PR либо независимый проверяющий.

## Действующая политика материала

Материал — платный конспект Бюлера XXXI (`buhler-xxxi-paid-shiksha-supplement.pdf`).
Решение принимает один предикат `BuhlerPupilSupplements::releasesFor()`:

1. флаг `buhler_pupil_supplements.runtime_enabled` (по умолчанию `false`), иначе — пусто;
2. пользователь аутентифицирован;
3. маркер готовности совпадает с проверенным хешем релиза;
4. курс 343 активен; `PaidShikshaEligibility::confirms()` — действующий период
   `SOURCE_OFFER_PAYMENT`, платеж `paid`, сумма > 0, без возврата, SKU совпадает с
   уровнем и сроком, `revoked_at` пуст, срок не истёк;
5. когорта ровно 81 / `buhler-ru-1923`;
6. окно главы открыто;
7. строка урока 2200 опубликована;
8. байты совпали с подписью.

Источники (база `2bb642ebd`, `origin/main`):

- [app/Services/Membership/BuhlerPupilSupplements.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/2bb642ebd/app/Services/Membership/BuhlerPupilSupplements.php) — `releasesFor()`, `cardsFor()`, `downloadFor()`;
- [app/Services/Membership/PaidShikshaEligibility.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/2bb642ebd/app/Services/Membership/PaidShikshaEligibility.php) — `confirms()`;
- [config/buhler_pupil_supplements.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/2bb642ebd/config/buhler_pupil_supplements.php) — флаг.

## Реальные точки входа

| Поверхность | Точка входа | Что делает |
|---|---|---|
| Интерфейс (кабинет) | [membership-status.blade.php#L31](https://github.com/gasyoun/Systema-Sanscriticum/blob/2bb642ebd/resources/views/student/partials/membership-status.blade.php#L31) | `cardsFor()`: ссылка на карточку главной кабинета (`/dvaram`) |
| Прямой маршрут | [routes/web/03-student-cabinet.php#L406-L408](https://github.com/gasyoun/Systema-Sanscriticum/blob/2bb642ebd/routes/web/03-student-cabinet.php#L406-L408) → [GatedAssetController::material](https://github.com/gasyoun/Systema-Sanscriticum/blob/2bb642ebd/app/Http/Controllers/GatedAssetController.php#L55-L69) | зарезервированное имя файла уходит в `supplementResponse(31)` |
| Соседний маршрут | [routes/web/03-student-cabinet.php#L89-L90](https://github.com/gasyoun/Systema-Sanscriticum/blob/2bb642ebd/routes/web/03-student-cabinet.php#L89-L90) | XXXII, та же политика, глава 32 |
| API | [routes/api.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/2bb642ebd/routes/api.php) | маршрута выдачи материала **нет** → N/A |

## Матрица 8 × 3 — флаг выключен (измерено)

Команда и условия — в разделе «Как воспроизвести». Колонка «Интерфейс» — настоящая
главная кабинета `GET /dvaram`, а не только partial.

| Роль | Ожидание | Интерфейс — факт | Прямой маршрут — факт | API |
|---|---|---|---|---|
| Гость | закрыто | `GET /dvaram` → 302, редирект на вход; карточки нет | 302 | N/A; листинг → 401 |
| Без покупки | закрыто | `GET /dvaram` → 200, карточка скрыта | 404 | N/A; листинг → 200, файла нет |
| Нужная покупка | закрыто | 200, карточка скрыта | 404 | N/A; листинг → 200, файла нет |
| Чужая покупка (оплачен `block_7` того же курса) | закрыто | 200, карточка скрыта | 404 | N/A; листинг → 200, файла нет |
| Истёкший доступ (grace ещё идёт) | закрыто | 200, карточка скрыта | 404 | N/A; листинг → 200, файла нет |
| Отозванный доступ | закрыто | 200, карточка скрыта | 404 | N/A; листинг → 200, файла нет |
| Неподтверждённая оплата (`pending`) | закрыто | 200, карточка скрыта | 404 | N/A; листинг → 200, файла нет |
| Ручной доступ (`SOURCE_MANUAL` без платежа) | закрыто | 200, карточка скрыта | 404 | N/A; листинг → 200, файла нет |

Факт совпал с ожиданием во всех 8 строках. Существенно для флага: выключенный флаг
закрывает материал даже для действующей покупки.

## Матрица 8 × 3 — флаг включён (ожидание; факт — на Linux)

Ожидания закреплены в тесте константой `FLAG_ON` и проверяются `assertSame` по каждой
ячейке. Здесь приведены как ожидания — **не как результаты**.

| Роль | Ожидание: карточка / маршрут | Факт на машине запуска |
|---|---|---|
| Гость | нет / 302 | не измерено (тест пропущен: нет `posix`) |
| Без покупки | нет / 404 | не измерено |
| Нужная покупка | показана / 200 | не измерено |
| Чужая покупка | нет / 404 | не измерено |
| Истёкший доступ | нет / 404 | не измерено |
| Отозванный доступ | нет / 404 | не измерено |
| Неподтверждённая оплата | нет / 404 | не измерено |
| Ручной доступ | нет / 404 | не измерено |

Что даёт проверка на Linux: проверяющий получает SHA, команду и таблицу; повторить
строки «нужная покупка» и «чужая покупка» на локальной фикстуре. Скрытая карточка сама
по себе не доказывает запрет — каждая строка обращается к прямому маршруту напрямую.

## Колонка API — N/A

Маршрута выдачи материала в API нет, поэтому по условию handoff колонка помечена N/A
со ссылкой на маршрутизацию и **исключена из PASS**. Чтобы N/A не был голословным,
тест `test_api_column_is_not_applicable_no_api_route_delivers_material` читает живой
список маршрутов:

- все четыре маршрута `GatedAssetController` — веб: `student.lesson.material`,
  `student.lesson.transcript`, `student.lesson.homework-file`,
  `student.buhler.pupil-supplement`;
- в префиксе `api/` нет ни одного GET/HEAD-маршрута материала. Появится — тест
  покраснеет и потребует дополнить матрицу.

Отдельно замечен и исключён `POST api/lessons/{lesson}/transcript`
([routes/api.php#L109-L111](https://github.com/gasyoun/Systema-Sanscriticum/blob/2bb642ebd/routes/api.php#L109-L111)):
это приём стенограммы от n8n по секрету, не выдача. Первая версия теста считала его
маршрутом материала — ложное срабатывание, исправлено (учитываются только GET/HEAD).

Осталась одна защита, не влияющая на PASS: листинг `GET /api/v1/courses/{slug}/lessons`
не называет имя файла и URL материала ни для одной из 8 ролей (измерено при
выключенном флаге).

## Навигация после оплаты — не право на материал

[PaymentController::success](https://github.com/gasyoun/Systema-Sanscriticum/blob/2bb642ebd/app/Http/Controllers/PaymentController.php#L784-L802)
только читает платёж и показывает страницу возврата; статус меняет один вебхук.
PR [#5247](https://github.com/gasyoun/Systema-Sanscriticum/pull/5247) (открыт, не слит)
добавляет на неё ссылку на купленный курс — это навигация. Право на материал она не
задаёт: его по-прежнему решает только `GatedAssetController::material`.
Тест `test_post_payment_navigation_is_not_a_right_to_the_material` это закрепляет и
на машине запуска пропущен (нужен POSIX).

## Как воспроизвести

Linux / macOS (полная матрица, 4 теста):

```sh
php artisan test --filter=MaterialAccessParityMatrixTest
# необязательно: выгрузить таблицы факта
MATERIAL_ACCESS_PARITY_EXPORT_DIR=/tmp/parity php artisan test --filter=MaterialAccessParityMatrixTest
```

Windows без `posix`: 2 теста выполняются (флаг выключен, цензус API), 2 пропускаются.

## Границы

- Уровень в матрице один — Club. Top, чужой плательщик, чужой SKU и прочие подслучаи
  покрывает существующий `tests/Feature/BuhlerXxxiSupplementTest.php`, чьи фикстуры
  переиспользованы; в эту матрицу они не входят.
- Карточка и маршрут читают один предикат `releasesFor()`, так что их совпадение
  заложено конструкцией; ценность теста — подстраховка по каждой роли, а не открытие.
- `REUSE_INDEX.md` (Uprava) и `FINDINGS.md` репозитория не сверялись — не хватило
  бюджета. Ближайший prior art найден внутри репозитория и назван выше.
- Обычные материалы урока (список `attachments`, гейт `LessonGate`) — другая политика,
  в этой матрице не сверялись.

## Evidence

Локальный прогон, Windows, PHP 8.3.36, PHPUnit 11.5.56, база `2bb642ebd`:

| Команда | Результат |
|---|---|
| `php -l tests/Feature/MaterialAccessParityMatrixTest.php` | No syntax errors |
| `phpunit --filter=MaterialAccessParityMatrixTest` (первый прогон) | 4 теста, 37 утверждений, 1 падение (цензус API) |
| `phpunit --filter=test_api_column_is_not_applicable` (после исправления) | OK, 1 тест, 4 утверждения |
| `test_flag_off_closes_every_role_including_a_valid_purchase` | PASS (в первом прогоне) |
| два флаг-включённых теста | SKIPPED (нет `posix`) |

Машина запуска — Windows, в воркдере нет `vendor/`. Тесты шли через вне-репозиторийный
bootstrap, который читает автозагрузчик основной копии только на чтение и
перепривязывает `App\`, `Tests\`, `Database\` к этому воркдеру (без копии `vendor/`,
без junction, без запуска composer). Проверка привязки:
`ReflectionClass('App\Console\Kernel')` → этот воркдер.

_Dr. Mārcis Gasūns_
