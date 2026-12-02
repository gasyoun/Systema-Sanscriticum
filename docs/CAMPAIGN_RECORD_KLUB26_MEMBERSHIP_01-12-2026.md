# Журнал кампании klub26 — запуск клубных тарифов с 1 декабря 2026 года

_Created: 01-12-2026 · Last updated: 01-12-2026_

Минт атрибуции по задаче H8761 для анонса начала клубных тарифов с 1 декабря 2026 года (три уровня в посте: Чандала 0 ₽, Шикша 2 000 ₽/мес, Арий 5 000 ₽/мес; внутренние ключи тиров в БД — free, club, top). Модуль `resources/tracked_links/klub26.php`: 16 ключей для четырех собственных площадок (`ors`, `mg`, `samskrtam`, `inst`) и четырех читательских действий (`free`, `club`, `top`, `p`).

Видимая ссылка поста — только `/ga/`-ключ; сырой UTM в текст не идет. Ключ `klub26-*-top` временно указывает на `/klub` до заведения и активации отдельного чекаут-тарифа Top (5 000 ₽/мес) в Filament (Human / Prod dependency H8761).

## Готовые ссылки — «Оповещения санскритян» (`@samskrte`, `ors`)

| Размещение | Креатив | Ссылка |
|---|---|---|
| telegram_samskrte / owned_channel | KLUB26-FREE ↔ `klub26_free` | [klub26_free](https://samskrte.ru/ga/klub26-ors-free) |
| telegram_samskrte / owned_channel | KLUB26-CLUB ↔ `klub26_club` | [klub26_club](https://samskrte.ru/ga/klub26-ors-club) |
| telegram_samskrte / owned_channel | KLUB26-TOP ↔ `klub26_top` | [klub26_top](https://samskrte.ru/ga/klub26-ors-top) |
| telegram_samskrte / owned_channel | KLUB26-P ↔ `klub26_p` | [klub26_p](https://samskrte.ru/ga/klub26-ors-p) |

## Готовые ссылки — личный канал М. Ю. Гасунса (`@MarcisGasuns`, `mg`)

| Размещение | Креатив | Ссылка |
|---|---|---|
| telegram_marcisgasuns / owned_channel | KLUB26-FREE ↔ `klub26_free` | [klub26_free](https://samskrte.ru/ga/klub26-mg-free) |
| telegram_marcisgasuns / owned_channel | KLUB26-CLUB ↔ `klub26_club` | [klub26_club](https://samskrte.ru/ga/klub26-mg-club) |
| telegram_marcisgasuns / owned_channel | KLUB26-TOP ↔ `klub26_top` | [klub26_top](https://samskrte.ru/ga/klub26-mg-top) |
| telegram_marcisgasuns / owned_channel | KLUB26-P ↔ `klub26_p` | [klub26_p](https://samskrte.ru/ga/klub26-mg-p) |

## Готовые ссылки — кросслинки `@samskrtamru` и `@institutsanskrita`

| Размещение | Креатив | Ссылка |
|---|---|---|
| samskrtam / crosslink | KLUB26-FREE ↔ `klub26_free` | [klub26_free](https://samskrte.ru/ga/klub26-samskrtam-free) |
| samskrtam / crosslink | KLUB26-CLUB ↔ `klub26_club` | [klub26_club](https://samskrte.ru/ga/klub26-samskrtam-club) |
| samskrtam / crosslink | KLUB26-TOP ↔ `klub26_top` | [klub26_top](https://samskrte.ru/ga/klub26-samskrtam-top) |
| samskrtam / crosslink | KLUB26-P ↔ `klub26_p` | [klub26_p](https://samskrte.ru/ga/klub26-samskrtam-p) |
| telegram_institutsanskrita / owned_channel | KLUB26-FREE ↔ `klub26_free` | [klub26_free](https://samskrte.ru/ga/klub26-inst-free) |
| telegram_institutsanskrita / owned_channel | KLUB26-CLUB ↔ `klub26_club` | [klub26_club](https://samskrte.ru/ga/klub26-inst-club) |
| telegram_institutsanskrita / owned_channel | KLUB26-TOP ↔ `klub26_top` | [klub26_top](https://samskrte.ru/ga/klub26-inst-top) |
| telegram_institutsanskrita / owned_channel | KLUB26-P ↔ `klub26_p` | [klub26_p](https://samskrte.ru/ga/klub26-inst-p) |

## Строки размещения (`campaign-record-template`, `/anons`)

Вид кампании (`Kind`): `обычное` (соответствует `anons:ops journal-add --campaign=klub26 --kind=обычное`).

| Campaign ID | Kind | Creative ID | Account or channel | Reader-facing short link | UTM source / medium / campaign / content / term |
|---|---|---|---|---|---|
| `klub26` — `membership_dec_2026` | обычное | `KLUB26-FREE` ↔ `klub26_free` | `ors`: `telegram_samskrte` / `owned_channel` | https://samskrte.ru/ga/klub26-ors-free | `telegram_samskrte` / `owned_channel` / `membership_dec_2026` / `klub26_free` / `membership` |
| `klub26` | обычное | `KLUB26-CLUB` ↔ `klub26_club` | `ors`: `telegram_samskrte` / `owned_channel` | https://samskrte.ru/ga/klub26-ors-club | `telegram_samskrte` / `owned_channel` / `membership_dec_2026` / `klub26_club` / `membership` |
| `klub26` | обычное | `KLUB26-TOP` ↔ `klub26_top` | `ors`: `telegram_samskrte` / `owned_channel` | https://samskrte.ru/ga/klub26-ors-top | `telegram_samskrte` / `owned_channel` / `membership_dec_2026` / `klub26_top` / `membership` |
| `klub26` | обычное | `KLUB26-P` ↔ `klub26_p` | `ors`: `telegram_samskrte` / `owned_channel` | https://samskrte.ru/ga/klub26-ors-p | `telegram_samskrte` / `owned_channel` / `membership_dec_2026` / `klub26_p` / `membership` |

Остальные поля шаблона:

| Field | Value |
|---|---|
| Text/version ID | пост анонса клубных тарифов с 1 декабря (v1, `anons` + `sokratil`) |
| Placement | `@samskrte` (основной) + собственные площадки при репосте по своим ключам |
| Publication time and zone | pending — заполнить через `anons:ops journal-fill --link=…` после публикации (МСК) |
| Post permalink | pending до публикации |
| Media master / published file | без отдельного медиафайла либо парная обложка клуба с `/klub` (`og-membership-club.webp`) |
| Final copy location | текст анонса в ответе сессии 01-12-2026; после публикации зафиксировать permalink |
| Cost and currency | 0 ₽, собственные каналы |
| Paid, free partner post, or owned placement | собственное размещение |
| Response owner | куратор: `@rusamskrtam` |
| 24h / 72h views / clicks / inquiries | снимать через 24ч и 72ч после публикации: `php artisan anons:ops metrics` (`anons_link_clicks`, агрегаты) |
| Suitable leads / payments / revenue | не приписывать оплату одному клику без наблюдаемой связи |
| Reported source for unattributed leads | `reported_source` отдельно; UTM не выдумывать |
| Findings and next action | после активации тарифа Top в Filament обновить destination `top` с `/klub` на `/checkout/<top_tariff_id>` |

_к.ф.н. М.Ю. Гасунс_
