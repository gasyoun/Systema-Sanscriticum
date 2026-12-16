# Runbook: запуск лестницы подписей v2 — 01-12-2026

_Решения: [ADR-0018](adr/0018-ladder-v2-launch-day.md) · Область: все денежные поверхности (`CONTEXT.md` → money surface)_

## 0. Проверки на проде ДО любых правок (read-only)

```bash
cd /var/www/samskrte   # путь уточнить по systemd-юниту деплоя

# 0.1 Какие флаги реально стоят (config:cache их морозит — читаем .env И config)
grep -E '^(MEMBERSHIP_TIERED|MEMBERSHIP_LADDER_V2_ENABLED|MEMBERSHIP_LADDER_V2_DATE|CLUB_MEMBERSHIP|RECORD_SUBSCRIPTION|BOOK_CLUB_SHOP)=' .env

# 0.2 Лестница уже активна по дате?
sudo -u www-data php artisan membership:activate-ladder-v2          # сухой прогон

# 0.3 Тарифы: активны ли basic и как они называются
sudo -u www-data php artisan tinker --execute="
foreach (App\Models\Tariff::whereIn('id',[5097,5098,5099,5038,5039,5040])->get(['id','title','price','is_active','membership_tier']) as \$t) {
  echo \$t->id.' | '.\$t->membership_tier.' | '.\$t->price.' | '.(\$t->is_active?'ON':'off').' | '.\$t->title.PHP_EOL;
}"

# 0.4 Проба кабинета: что она сейчас думает про /library
sudo -u www-data php artisan cabinet:probe --fail-on-critical      # ожидаем soft по hybrid /library
```

Ожидаемые находки, которые меняют план:
- `MEMBERSHIP_TIERED` пусто/`false` → 1 000 ₽ = доступ за 2 000 ₽, флип обязателен (§3.1);
- `RECORD_SUBSCRIPTION=true` → `/podpiska-zapisi` уже публична, архивные подписки продаются (в аудит);
- `BOOK_CLUB_SHOP=true` → книжный клуб берёт деньги (в аудит, см. дефект ветки оплаты).

## 1. PR (патч-набор)

| # | Файл | Что меняется |
|---|---|---|
| 1 | `app/Http/Controllers/MembershipController.php` | снять `abort_unless(... isSuperAdmin())`, оставить гейт `features.club_membership`; убрать из docblock «публичный запуск после 1 января 2027» |
| 2 | `resources/views/shop/club.blade.php` | заголовки таблицы сравнения и `og:image:alt` — из `$labels`, не хардкод |
| 3 | `app/Services/Membership/ClubEntitlement.php` | обход для staff (`Roles::MANAGER/ADMIN/ACCOUNTANT/SUPER_ADMIN`) и исключение для `library`: владелец купленных записей проходит |
| 4 | `app/Http/Controllers/Concerns/StudentDashboardConcerns.php` + `StudentMiscConcerns.php` | вместо `abort(403)` — редирект на страницу апгрейда |
| 5 | новый контроллер + view | страница апгрейда: состав «Оптимального»/«Максимального», цена из БД, кнопка на `/klub` |
| 6 | `app/Http/Controllers/ShopController.php` | для курса `membership.club.course_slug` тарифы фильтруются по `membership_tier IS NULL` |
| 7 | новый `app/Console/Commands/RenameLadderV2TariffTitles.php` | идемпотентно, сухой прогон по умолчанию: `basic → «Оптимальный»`, `club → «Максимальный»`, `top → «Премиум»`; цена/срок не трогаются |
| 8 | layout кабинета + миграция/поле | закрываемый баннер: «С 1 декабря библиотека и стандартные упражнения входят в подписку «Оптимальный» — 1 000 ₽/мес. Купленные курсы и записи остаются с вами. Посмотреть тарифы →» |
| 9 | `tests/Feature/Membership/LadderV2Test.php` (+ новые) | staff-обход, owned-полка, фильтр тарифов на странице курса, рендер таблицы подписей, идемпотентность переименования, баннер только без tier |

## 2. Прод-шаги после мержа (в этом порядке)

1. `MEMBERSHIP_TIERED=true` в `.env`, бэкап `.env` рядом, `config:clear && config:cache`.
2. `sudo -u www-data php artisan membership:activate-ladder-v2 --apply` (если §0.3 показал `off`).
3. `sudo -u www-data php artisan membership:rename-ladder-v2-tariff-titles --apply`.
4. Smoke кассы (§3) — до объявления.
5. Пост в канале, баннер уже живёт из PR.

## 3. Smoke, который считается приёмкой

1. Аноним: `GET /klub` → 200 (было 404).
2. На `/klub` карточки и таблица называют уровни одинаково: Базовый / Оптимальный / Максимальный / Премиум.
3. `POST payment.create` на тариф basic → pending 1 000, ключ `membership_basic_1m`.
4. Вебхук `paid` → `ClubMembership` с `tier_code=basic` (после флипа `MEMBERSHIP_TIERED`), а не `club`.
5. Бесплатный пользователь: `/dvaram/library` → страница апгрейда, не 403; баннер виден, закрывается и не возвращается.
6. Владелец купленного курса без членства: `/dvaram/library` → 200, полка `owned` на месте.
7. Manager: `/dvaram/library` и `/dvaram/skill-drills` → 200; `cabinet:probe` без soft по `hybrid /library`.
8. `/online/<club-slug>` не показывает membership-тарифы.
9. Топ: карточка без чекаута.
10. Архивные подписки и книжный клуб: лендинги 200, цены из БД (полный аудит — отдельным заходом).

## 4. Откат (триггер — провал п.3.3/3.4)

```bash
# 1) вернуть старые имена и открытый доступ
MEMBERSHIP_LADDER_V2_ENABLED=false   # в .env
php artisan config:clear && php artisan config:cache
# 2) после даты тарифы basic остаются активными — снять отдельно
php artisan tinker --execute="App\Models\Tariff::where('membership_tier','basic')->update(['is_active'=>false]);"
```

Откат возвращает и подписи, и доступ: `LadderV2::active()` — один рубильник на две вещи (ADR-0018, Consequences).

## 5. Открытые факты (нужен доступ к проду)

- Состояние `MEMBERSHIP_TIERED`, `RECORD_SUBSCRIPTION`, `BOOK_CLUB_SHOP` в прод `.env`.
- Запускалась ли `membership:activate-ladder-v2 --apply` в 00:05 и с каким исходом.
- Тикущее состояние `cabinet_probe_runs` по `hybrid /library`.
- `is_visible` у курса `club` (влияет на то, что видит аноним по прямой ссылке).
