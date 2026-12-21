# Практика H9129: матрица доступа к архиву Ария

_Created: 19-12-2026 · Last updated: 19-12-2026_

_к.ф.н. М.Ю. Гасунс_

Мотивирующий PR: [gasyoun/Systema-Sanscriticum#4837](https://github.com/gasyoun/Systema-Sanscriticum/pull/4837)
(коммит `9e00b87ef61e21abc381eb4f965bcafc2d6aff3d`, 14-12-2026). Исходная регрессия:
на проде живой Арий открывал 0 из 52 курсов — `coversCourse()` требовал
`club_included = true` до обращения к allowlist, а часть дефолтных slug'ов не
стояла на полке.

Это учебная практика, а не описание новой политики. Код продакшена не менялся:
добавлены только регрессионный тест
[`ArchiveAccessMatrixPracticeTest.php`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/tests/Feature/Membership/ArchiveAccessMatrixPracticeTest.php)
и этот конспект.

## Откуда выводятся ожидания

Контур — утвержденное трехплановое предложение
(`features.membership_three_tier_offer = ON`): Чандала (`free`), Шикша (`club`),
Арий (`top`).

- **Арий (`Top`)** — явный allowlist (`membership.top_archive.course_slugs`)
  источник правды. `TopArchiveAllowlist::allows()` для Ария пропускает только
  slug из списка, а `ClubEntitlement::coversCourse()` равно
  `allows(user, 'recordings') && (listed(...) || courseIsIncluded(...))`.
  Поэтому курс из списка открыт даже с `club_included = false` (off-shelf), а
  курс вне списка закрыт даже с `club_included = true` (на полке).
- **Шикша (`Club`)** — младший тир того же предложения. В этом контуре
  `archiveEntitlementFor()` для клубного периода оффера возвращает `false`,
  значит `allows(user, 'recordings') = false` и закрыты все четыре клетки.
  Курс, который allowlist открывает Арию, младшему тиру не наследуется.

Тест гоняет запросы через настоящий маршрут видеопейлоада
`student.recording.gate` (`GET /c/{slug}/u/{lessonId}/video/youtube`) на
синтетических курсах и аккаунтах. Прочие права изолированы: у аккаунта нет
групп матричных курсов, нет оплат обычных курсов и нет грантов на уроки
(проверяется ассертами внутри теста).

## Прогноз — заполни до запуска

Отметь «открыт» (302 на embed) или «закрыт» (404) для каждой строки, не
подглядывая в ключ ниже.

| № | Тир | Курс в allowlist | `club_included` | Прогноз |
|---|---|---|---|---|
| 1 | Арий (`Top`) | да | `true` (на полке) | |
| 2 | Арий (`Top`) | да | `false` (off-shelf) | |
| 3 | Арий (`Top`) | нет | `true` (на полке) | |
| 4 | Арий (`Top`) | нет | `false` (off-shelf) | |
| 5 | Шикша (`Club`) | да | `true` (на полке) | |
| 6 | Шикша (`Club`) | да | `false` (off-shelf) | |
| 7 | Шикша (`Club`) | нет | `true` (на полке) | |
| 8 | Шикша (`Club`) | нет | `false` (off-shelf) | |

Вопрос на понимание: почему клетка 4 закрыта, хотя курс лежит на полке?
Ответ: для Ария список — не «дополнение к полке», а единственный источник
правды (PR #4837); полка сама по себе его больше не открывает.

## Ключ ответа и наблюдения (19-12-2026)

Ожидания зафиксированы в тесте до первого запуска; наблюдения сняты на
`0ca6f3da328d98c3bcdbd13aa7790006c8a77f05` (тогдашний `origin/main`).

| № | Тир | Allowlist | `club_included` | Ожидание | Наблюдение | Ответ маршрута |
|---|---|---|---|---|---|---|
| 1 | Арий (`Top`) | да | `true` | открыт | открыт | 302 → `youtube-nocookie` embed |
| 2 | Арий (`Top`) | да | `false` | открыт | открыт | 302 → `youtube-nocookie` embed |
| 3 | Арий (`Top`) | нет | `true` | закрыт | закрыт | 404 |
| 4 | Арий (`Top`) | нет | `false` | закрыт | закрыт | 404 |
| 5 | Шикша (`Club`) | да | `true` | закрыт | закрыт | 404 |
| 6 | Шикша (`Club`) | да | `false` | закрыт | закрыт | 404 |
| 7 | Шикша (`Club`) | нет | `true` | закрыт | закрыт | 404 |
| 8 | Шикша (`Club`) | нет | `false` | закрыт | закрыт | 404 |

Все восемь исходов совпали: 2 открытых (Арий + allowlist, включая off-shelf) и
6 закрытых (в том числе недоступный младшему тиру allowlisted-курс).

## Как воспроизвести

```bash
cd <worktree>
git rev-parse HEAD   # 0ca6f3da328d98c3bcdbd13aa7790006c8a77f05
php vendor/bin/phpunit tests/Feature/Membership/ArchiveAccessMatrixPracticeTest.php
# exit 0: OK (1 test, 24 assertions)
```

Соседнее покрытие (переиспользуем, не дублируем):

```bash
php vendor/bin/phpunit --filter='TopArchiveAllowlistTest|ThreeTierOfferAccessBoundaryTest|ClubEntitlementAccessTest'
# exit 0: OK (28 tests, 84 assertions)
```

Демонстрация чувствительности — откат к исторической версии
`ClubEntitlement.php` до PR #4837 (изолированная мутация на один файл):

```bash
git show '9e00b87ef^:app/Services/Membership/ClubEntitlement.php' > app/Services/Membership/ClubEntitlement.php
php vendor/bin/phpunit tests/Feature/Membership/ArchiveAccessMatrixPracticeTest.php
# exit 1: Клетка top|allowed|off_shelf: ожидалось «open», наблюдается «denied»
git checkout -- app/Services/Membership/ClubEntitlement.php
php vendor/bin/phpunit tests/Feature/Membership/ArchiveAccessMatrixPracticeTest.php
# exit 0: OK (1 test, 24 assertions)
```

Мутация ловится ровно на клетке 2 — allowlisted off-shelf курс Ария, то есть
на исходной регрессии «0 из 52». Остальные клетки до и после фикса совпадают.

## Переиспользование и границы

- В репозитории нет `REUSE_MAP.md`; в `FINDINGS.md` на 19-12-2026 нет
  упоминаний `top_archive`, «Арий» или `allowlist`. Поиск занял меньше
  отведенных 4 минут.
- Существующие тесты проверяют правило на уровне сервиса
  (`TopArchiveAllowlistTest`) и границы тиров на маршруте
  (`ThreeTierOfferAccessBoundaryTest`), но не собирают все восемь клеток в
  одном проходе через `student.recording.gate` — это и добавляет практика.
- Контур `membership_three_tier_offer = OFF` (легаси-Шикша сохраняет архив) в
  матрицу не входит и уже закреплен
  `TopArchiveAllowlistTest::test_the_allowlist_does_not_touch_legacy_club_access`.
- Окружение прогона: macOS, PHP 8.6.0; зависимости поставлены локально в
  worktree командой `composer install --ignore-platform-req=ext-zip` (в lock
  `spatie/laravel-backup` требует `ext-zip ^1.14`). Живые данные, прод-код и
  деплой не затрагивались.
