# tests

По умолчанию unit- и feature-тесты используют SQLite в памяти через [`phpunit.xml`](../phpunit.xml). Для обычного локального прогона отдельный сервер БД не нужен.

## Запуск

```bash
php artisan test                          # обычный набор PHPUnit
php artisan test --filter=CourseBlockTest # конкретный класс
php artisan test tests/Unit/              # только unit
php artisan test tests/Feature/           # только feature
```

Не путайте этот набор с браузерными тестами [Dusk](../docs/DUSK_LOCAL_WINDOWS.md) и отдельной [проверкой MySQL 8.4 в CI](../.github/workflows/ci.yml) для транзакций оплаты и вебхуков.

## Структура

```
tests/
├── TestCase.php             # базовый класс тестов Laravel
├── CreatesApplication.php   # трейт для bootstrap приложения
├── Unit/
│   ├── CourseBlockTest.php  # логика isCurrent() с граничными датами
│   ├── LessonTest.php       # методы модели Lesson
│   └── ExampleTest.php      # пример
└── Feature/
    ├── Shop/
    │   └── CourseShowTest.php       # страница курса в магазине
    ├── Student/
    │   ├── LessonAccessTest.php     # контроль доступа к урокам через группы
    │   └── OpenLessonsTest.php      # бесплатные уроки
    └── ExampleTest.php
```

## Конфигурация (`phpunit.xml`)

- **БД обычного набора**: SQLite in-memory (`:memory:`). Подготовку и очистку БД задаёт сам тест, например с помощью `RefreshDatabase`.
- **Env**: `APP_ENV=testing`, `CACHE_DRIVER=array`, `QUEUE_CONNECTION=sync`.
- **Покрытие**: источник — `app/` directory.

## Как набор идёт в CI

В CI набор делится на шесть частей, они идут параллельно (`php-shards` в [`ci.yml`](../.github/workflows/ci.yml)). Обязательная проверка одна, `PHP 8.3 — tests`: она зелёная, только если прошли все части, проверки стиля и `composer audit`.

- Новый тест регистрировать не нужно: файлы берутся из каталогов, указанных в `phpunit.xml`.
- [`scripts/ci_test_shards.py`](../scripts/ci_test_shards.py) раскладывает файлы по частям и после прогона сверяет отчёты: каждый файл должен отработать ровно один раз.
- Чтобы повторить часть у себя: `python scripts/ci_test_shards.py split 3 6 phpunit.shard.xml`, затем `php artisan test --configuration=phpunit.shard.xml`.
- Если части заметно разошлись по времени, скачайте отчёты `php-part-*` из полного прогона и обновите веса: `python scripts/ci_test_shards.py timings junit-*.xml`.
- Покрытие собирается только для pull request.

## Приоритеты для написания новых тестов

Покрытие выросло (свыше тысячи тестов); перечисленная ранее критичная логика
покрыта: `CheckoutPriceTest` / `LoyaltyDiscountTest` (цены, лояльность, промокоды),
`TochkaWebhookTest` (доступ после оплаты), `tests/Feature/Activity/`
(`ActivityTracker`), `CourseLandingPageTest` (рендер лендингов). Новые тесты —
в первую очередь для новых денежно- и доступно-критичных изменений (см.
`CLAUDE.md`, раздел Money contour).
