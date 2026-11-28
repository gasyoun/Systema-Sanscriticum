# Журнал кампаний series26 — ключи карточек курсов для постов серий

_Created: 29-11-2026 · Last updated: 29-11-2026_

Раунд 6 линии H8643: 24 поста серий (НЕДЕЛЯ В ГРУППАХ, ЛОВУШКА, СЛОВО С ИСТОРИЕЙ, ВОПРОС ИЗ КЛАССА), переписанных под канон 28-11-2026, выходили без ссылки на курс, а канон требует `/ga/`-ключ под якорем-названием курса (D8/D12, протоколы Uprava `reports/DECISIONS_SAMSKRTE_TRAP_POSTS_GRILL_10-11-2026.md`, `…ROUND5_28-11-2026.md`). Модуль `resources/tracked_links/series26.php`: по одному ключу на курс и канал, креатив p — читательское действие поста, страница курса (как `sl25-inst-p`).

Видимая ссылка поста — только `/ga/`-ключ; сырой UTM в текст не идёт. Тело слота календаря одно на все площадки кросспоста, поэтому в посте стоит ключ первой TG-площадки слота: «Неделя в группах» и «Вопрос из класса» — inst, «Ловушка» — samskrtam, «Слово с историей» — ors. Переходы по зеркальным копиям считаются под первой площадкой.

Четыре кампании взяты из своих волн без изменений (slug, `utm_campaign`, `utm_term`, префикс `utm_content` как в модулях vas26/syn26/san26/up26); у san26 креатив p новый. Карточки Гиты (4-й цикл) и групп Кочергиной (62, 63) кампаний не имеют — их ключи не минчены, имена за MG.

## Готовые ссылки — @institutsanskrita

| Размещение | Креатив | Ссылка |
|---|---|---|
| telegram_institutsanskrita / owned_channel | VAS26-P ↔ `vas26_p` | [vas26_p](https://samskrte.ru/ga/vas26-inst-p) |
| telegram_institutsanskrita / owned_channel | SYN26-P ↔ `syn26_p` | [syn26_p](https://samskrte.ru/ga/syn26-inst-p) |
| telegram_institutsanskrita / owned_channel | SAN26-P ↔ `san26_p` | [san26_p](https://samskrte.ru/ga/san26-inst-p) |
| telegram_institutsanskrita / owned_channel | U26-P ↔ `u26_p` | [u26_p](https://samskrte.ru/ga/up26-inst-p) |

## Готовые ссылки — @samskrtamru

| Размещение | Креатив | Ссылка |
|---|---|---|
| samskrtam / crosslink | VAS26-P ↔ `vas26_p` | [vas26_p](https://samskrte.ru/ga/vas26-samskrtam-p) |
| samskrtam / crosslink | SYN26-P ↔ `syn26_p` | [syn26_p](https://samskrte.ru/ga/syn26-samskrtam-p) |
| samskrtam / crosslink | SAN26-P ↔ `san26_p` | [san26_p](https://samskrte.ru/ga/san26-samskrtam-p) |
| samskrtam / crosslink | U26-P ↔ `u26_p` | [u26_p](https://samskrte.ru/ga/up26-samskrtam-p) |

## Готовые ссылки — «Оповещения санскритян»

| Размещение | Креатив | Ссылка |
|---|---|---|
| telegram_samskrte / owned_channel | SAN26-P ↔ `san26_p` | [san26_p](https://samskrte.ru/ga/san26-ors-p) |

Ключи `vas26-ors-p`, `syn26-ors-p`, `up26-ors-p` этой площадки сминчены в первых волнах кампаний и здесь не повторяются.

## Строки размещения (campaign-record-template, /anons)

Один ключ служит всем постам серии об этом курсе на этой площадке; строка журнала хранит первую публикацию с ключом, клики по постам различаются по времени в `anons_link_clicks`.

| Campaign ID | Kind (вид кампании) | Creative ID | Account or channel | Reader-facing short link | UTM source / medium / campaign / content / term |
|---|---|---|---|---|---|
| `vas26` — `vasishtha_open_oct_2026` | обычное | `VAS26-P` ↔ `vas26_p` | `inst`: `telegram_institutsanskrita` / `owned_channel` | https://samskrte.ru/ga/vas26-inst-p | `telegram_institutsanskrita` / `owned_channel` / `vasishtha_open_oct_2026` / `vas26_p` / `slow_reading` |
| `vas26` | обычное | `VAS26-P` ↔ `vas26_p` | `samskrtam`: `samskrtam` / `crosslink` | https://samskrte.ru/ga/vas26-samskrtam-p | `samskrtam` / `crosslink` / `vasishtha_open_oct_2026` / `vas26_p` / `slow_reading` |
| `syn26` — `syntax_open_oct_2026` | обычное | `SYN26-P` ↔ `syn26_p` | `inst` | https://samskrte.ru/ga/syn26-inst-p | `telegram_institutsanskrita` / `owned_channel` / `syntax_open_oct_2026` / `syn26_p` / `advanced` |
| `syn26` | обычное | `SYN26-P` ↔ `syn26_p` | `samskrtam` | https://samskrte.ru/ga/syn26-samskrtam-p | `samskrtam` / `crosslink` / `syntax_open_oct_2026` / `syn26_p` / `advanced` |
| `san26` — `sankhya_kurs_oct_2026` | обычное | `SAN26-P` ↔ `san26_p` | `ors`: `telegram_samskrte` / `owned_channel` | https://samskrte.ru/ga/san26-ors-p | `telegram_samskrte` / `owned_channel` / `sankhya_kurs_oct_2026` / `san26_p` / `philosophy` |
| `san26` | обычное | `SAN26-P` ↔ `san26_p` | `inst` | https://samskrte.ru/ga/san26-inst-p | `telegram_institutsanskrita` / `owned_channel` / `sankhya_kurs_oct_2026` / `san26_p` / `philosophy` |
| `san26` | обычное | `SAN26-P` ↔ `san26_p` | `samskrtam` | https://samskrte.ru/ga/san26-samskrtam-p | `samskrtam` / `crosslink` / `sankhya_kurs_oct_2026` / `san26_p` / `philosophy` |
| `up26` — `upanishady_webinar_oct_2026` | разовое | `U26-P` ↔ `u26_p` | `inst` | https://samskrte.ru/ga/up26-inst-p | `telegram_institutsanskrita` / `owned_channel` / `upanishady_webinar_oct_2026` / `u26_p` / `philosophy` |
| `up26` | разовое | `U26-P` ↔ `u26_p` | `samskrtam` | https://samskrte.ru/ga/up26-samskrtam-p | `samskrtam` / `crosslink` / `upanishady_webinar_oct_2026` / `u26_p` / `philosophy` |

Вид кампании (шаг 0 минта, `anons:plan-occasions`, 29-11-2026): все предстоящие занятия — `обычное`, 124 повода по семи карточкам (четыре курса здесь плюс Гита и обе группы Кочергиной), без обзорных и разовых. Вид up26 взят из журнала кампании: это волна вебинара, её строки `up26-ors-c`/`up26-ors-p` несут `разовое` (журнал волны: [CAMPAIGN_RECORD_UP26_UPANISHADY_WEBINAR_04-10-2026.md](CAMPAIGN_RECORD_UP26_UPANISHADY_WEBINAR_04-10-2026.md)).
Уточнение 29-11-2026 (по независимому обзору #4589). Правило вида — в `AnonsOccasionSelector`: «обзорное» — строка `is_overview`, «разовое» — у курса нет недельного ритма, «обычное» — остальное. Замер `anons:plan-occasions --json` выше — это прод (только чтение), из репозитория он не воспроизводится. Вид up26 `разовое` подтверждается не записью волны (в ней вида нет), а строками журнала на проде и примером в [ANONS_PUBLISHING_V2.md](ANONS_PUBLISHING_V2.md) («журнал на ту же дату — … up26 [разовое] ×2»).


Остальные поля шаблона, общие для всех строк:

| Field | Value |
|---|---|
| Text/version ID | тело слота календаря (`content_calendar_slots`), версия после правки ссылки |
| Placement | пост серии по рубрике слота; аккаунт — как в строке выше |
| Publication time and zone | pending — первая публикация с ключом; заполнить `anons:ops journal-fill --link=…` (МСК; t.me/s/ показывает UTC, +3ч) |
| Post permalink | pending до публикации |
| Media master / published file | не применимо: текстовый пост с картинкой слота, `/ga/`-ссылка стоит в тексте |
| Final copy location | `content_calendar_slots.body`; до правки — дамп слотов линии H8643 (28-11-2026) |
| Cost and currency | 0 ₽, собственные каналы |
| Paid, free partner post, or owned placement | собственное размещение |
| Response owner | куратор: @rusamskrtam |
| 24h / 72h views / clicks / inquiries | снимать через 24ч и 72ч после первой публикации: `php artisan anons:ops metrics` (`anons_link_clicks`, агрегаты) |
| Suitable leads / payments / revenue | не приписывать оплату одному клику без наблюдаемой связи |
| Reported source for unattributed leads | `reported_source` отдельно; UTM не выдумывать |
| Findings and next action | ключи заминчены; после публикации — `journal-fill` с permalink/временем, затем метрики 24h/72h |

_к.ф.н. М.Ю. Гасунс_
