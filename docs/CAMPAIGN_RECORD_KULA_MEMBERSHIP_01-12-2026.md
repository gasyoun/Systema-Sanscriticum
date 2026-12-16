# Журнал кампании kula — запуск клубных тарифов с 1 декабря 2026 года

_Created: 01-12-2026 · Last updated: 02-12-2026_

Минт атрибуции по задаче H8761 для анонса начала клубных тарифов с 1 декабря 2026 года (три уровня в посте: Чандала 0 ₽, Шикша 2 000 ₽/мес, Арий 5 000 ₽/мес; внутренние ключи тиров в БД — free, club, top). Модуль `resources/tracked_links/kula.php`: 16 ключей для четырех собственных площадок (`ors`, `mg`, `samskrtam`, `inst`) и четырех читательских действий (`1` — бесплатный вход Чандала, `2` — оплата Шикша, `3` — оплата/страница Арий, `4` — общая страница тарифов).

Видимая ссылка поста — только `/ga/`-ключ; сырой UTM в текст не идет. Ключ `kula-*-3` временно указывает на `/klub` до заведения и активации отдельного чекаут-тарифа Top (5 000 ₽/мес) в Filament (Human / Prod dependency H8761).

## Готовые ссылки — «Оповещения санскритян» (`@samskrte`, `ors`)

| Размещение | Креатив | Ссылка |
|---|---|---|
| telegram_samskrte / owned_channel | KULA-1 ↔ `kula_1` | [kula_1](https://samskrte.ru/ga/kula-ors-1) |
| telegram_samskrte / owned_channel | KULA-2 ↔ `kula_2` | [kula_2](https://samskrte.ru/ga/kula-ors-2) |
| telegram_samskrte / owned_channel | KULA-3 ↔ `kula_3` | [kula_3](https://samskrte.ru/ga/kula-ors-3) |
| telegram_samskrte / owned_channel | KULA-4 ↔ `kula_4` | [kula_4](https://samskrte.ru/ga/kula-ors-4) |

## Готовые ссылки — личный канал М. Ю. Гасунса (`@MarcisGasuns`, `mg`)

| Размещение | Креатив | Ссылка |
|---|---|---|
| telegram_marcisgasuns / owned_channel | KULA-1 ↔ `kula_1` | [kula_1](https://samskrte.ru/ga/kula-mg-1) |
| telegram_marcisgasuns / owned_channel | KULA-2 ↔ `kula_2` | [kula_2](https://samskrte.ru/ga/kula-mg-2) |
| telegram_marcisgasuns / owned_channel | KULA-3 ↔ `kula_3` | [kula_3](https://samskrte.ru/ga/kula-mg-3) |
| telegram_marcisgasuns / owned_channel | KULA-4 ↔ `kula_4` | [kula_4](https://samskrte.ru/ga/kula-mg-4) |

## Готовые ссылки — кросслинки `@samskrtamru` и `@institutsanskrita`

| Размещение | Креатив | Ссылка |
|---|---|---|
| samskrtam / crosslink | KULA-1 ↔ `kula_1` | [kula_1](https://samskrte.ru/ga/kula-samskrtam-1) |
| samskrtam / crosslink | KULA-2 ↔ `kula_2` | [kula_2](https://samskrte.ru/ga/kula-samskrtam-2) |
| samskrtam / crosslink | KULA-3 ↔ `kula_3` | [kula_3](https://samskrte.ru/ga/kula-samskrtam-3) |
| samskrtam / crosslink | KULA-4 ↔ `kula_4` | [kula_4](https://samskrte.ru/ga/kula-samskrtam-4) |
| telegram_institutsanskrita / owned_channel | KULA-1 ↔ `kula_1` | [kula_1](https://samskrte.ru/ga/kula-inst-1) |
| telegram_institutsanskrita / owned_channel | KULA-2 ↔ `kula_2` | [kula_2](https://samskrte.ru/ga/kula-inst-2) |
| telegram_institutsanskrita / owned_channel | KULA-3 ↔ `kula_3` | [kula_3](https://samskrte.ru/ga/kula-inst-3) |
| telegram_institutsanskrita / owned_channel | KULA-4 ↔ `kula_4` | [kula_4](https://samskrte.ru/ga/kula-inst-4) |

## Строки размещения (`campaign-record-template`, `/anons`)

Вид кампании (`Kind`): `обычное` (соответствует `anons:ops journal-add --campaign=kula --kind=обычное`).

| Campaign ID | Kind | Creative ID | Account or channel | Reader-facing short link | UTM source / medium / campaign / content / term |
|---|---|---|---|---|---|
| `kula` — `membership_dec_2026` | обычное | `KULA-1` ↔ `kula_1` | `ors`: `telegram_samskrte` / `owned_channel` | https://samskrte.ru/ga/kula-ors-1 | `telegram_samskrte` / `owned_channel` / `membership_dec_2026` / `kula_1` / `membership` |
| `kula` | обычное | `KULA-2` ↔ `kula_2` | `ors`: `telegram_samskrte` / `owned_channel` | https://samskrte.ru/ga/kula-ors-2 | `telegram_samskrte` / `owned_channel` / `membership_dec_2026` / `kula_2` / `membership` |
| `kula` | обычное | `KULA-3` ↔ `kula_3` | `ors`: `telegram_samskrte` / `owned_channel` | https://samskrte.ru/ga/kula-ors-3 | `telegram_samskrte` / `owned_channel` / `membership_dec_2026` / `kula_3` / `membership` |
| `kula` | обычное | `KULA-4` ↔ `kula_4` | `ors`: `telegram_samskrte` / `owned_channel` | https://samskrte.ru/ga/kula-ors-4 | `telegram_samskrte` / `owned_channel` / `membership_dec_2026` / `kula_4` / `membership` |

Остальные поля шаблона:

| Field | Value |
|---|---|
| Text/version ID | пост анонса клубных тарифов с 1 декабря (v2, `anons` + `sokratil`, ключи `kula-ors-1..4`) |
| Placement | `@samskrte` (основной) + собственные площадки при репосте по своим ключам |
| Publication time and zone | pending — заполнить через `anons:ops journal-fill --link=…` после публикации (МСК) |
| Post permalink | pending до публикации |
| Media master / published file | без отдельного медиафайла либо парная обложка клуба с `/klub` (`og-membership-club.webp`) |
| Final copy location | текст анонса в ответе сессии 02-12-2026; после публикации зафиксировать permalink |
| Cost and currency | 0 ₽, собственные каналы |
| Paid, free partner post, or owned placement | собственное размещение |
| Response owner | куратор: `@rusamskrtam` |
| 24h / 72h views / clicks / inquiries | снимать через 24ч и 72ч после публикации: `php artisan anons:ops metrics` (`anons_link_clicks`, агрегаты) |
| Suitable leads / payments / revenue | не приписывать оплату одному клику без наблюдаемой связи |
| Reported source for unattributed leads | `reported_source` отдельно; UTM не выдумывать |
| Findings and next action | после активации тарифа Top в Filament обновить destination `3` с `/klub` на `/checkout/<top_tariff_id>` |

_к.ф.н. М.Ю. Гасунс_
