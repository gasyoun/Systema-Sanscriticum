# CAMPAIGN_RECORD_KULA_MEMBERSHIP_01-12-2026.meta.md — метадок о журнале кампании kula

_Created: 01-12-2026 · Last updated: 02-12-2026_

Метадок-компаньон к [docs/CAMPAIGN_RECORD_KULA_MEMBERSHIP_01-12-2026.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/CAMPAIGN_RECORD_KULA_MEMBERSHIP_01-12-2026.md): что вокруг журнала и чего в нем самом нет.

## Предмет

- **Документ:** журнальная заготовка минта `/ga/`-ключей кампании `kula` (`membership_dec_2026`, задача H8761) по шаблону `campaign-record-template`: 16 ключей, 4 собственных канала (`ors`, `mg`, `samskrtam`, `inst`), 4 читательских действия (`1` → `/login` / Чандала, `2` → `/checkout/5038` / Шикша, `3` → `/klub` / Арий, `4` → `/klub`).
- **Назначение:** единая точка связи готовых ссылок поста, UTM-разметки и постоперационного хвоста публикации (`permalink`, МСК, метрики 24h/72h).
- **Аудитория:** MG, куратор, исполнитель метрического прохода.
- **Формат/контракт:** 152-ФЗ — только агрегаты; `creative_id` ↔ `utm_content` (`KULA-1` ↔ `kula_1` и т. д.); `Kind = обычное` для `anons:ops journal-add --campaign=kula --kind=обычное`.

## Происхождение

- **Документ создан:** 01-12-2026, переименован под канонический слаг `kula` 02-12-2026 (H8761, PR рядом с модулем `resources/tracked_links/kula.php` — born-documented).
- **Метод:** производный бриф по `/anons-attribution-mint` §1b; адреса `/login`, `/checkout/5038`, `/klub` проверены живыми запросами 01-12-2026 (`200 OK`).
- **Сопровождение:** после заведения активного тарифа Top (`5 000 ₽/мес`) в Filament и снятия заглушки на `/klub` перевести `destination` ключа `3` с `/klub` на `/checkout/<top_tariff_id>`; после публикации закрыть хвост `journal-fill` и снять метрики 24h/72h.

## Границы

- Ключи `kula` сами по себе не включают `MEMBERSHIP_TOP` и не открывают чекаут Top: технические гейты и поверхности (`SamudraController`, `GrammarConcordanceController`, `MetodichkaController`) идут отдельным PR по H8761 (#4634).
- Немонтированные каналы (например, `vk`, `is`, `it`) и немонтированные креативы сохраняют `404`.

_к.ф.н. М.Ю. Гасунс_
