# SRS round-trip: переносимые случаи и раздел SKILL.md (приложение H9300)

_Created: 27-12-2026 · Last updated: 27-12-2026_

_к.ф.н. М.Ю. Гасунс_

Приложение к [SRS_ROUNDTRIP_INTEGRITY_2026-12-27.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/SRS_ROUNDTRIP_INTEGRITY_2026-12-27.md): что из проверки H9300 переносится в Kosha и SanskritLexicography. Ни один из случаев в тех репозиториях кодом не проверялся; правок там нет.

## 1. Переносимые случаи (без правок в чужих репозиториях)

**Kosha.** Опора: `data/srs/srs-deck-b1-demo.json` — 164 карточки с ключами `slp1`/`deva`/`iast`; на момент проверки файл NFC-стабилен и не содержит ни одного разлагаемого символа деванагари, поэтому тест «NFC ≠ NFD» на нём сегодня пустой.

| Случай | Как переносить |
|---|---|
| K1 | Ключ карты — `slp1` (ASCII), так что нормализация деванагари на ключ не влияет; проверять байт-в-байт надо `deva` и `iast`, а для NFC/NFD добавлять в синтетическую фикстуру `ऩ`/`ऩ` — в живом датасете таких символов нет |
| K2 | Составной ключ датасета (`dict` + headword) собирать с префиксом длины, как `StartChteniyaSrsDeck::cardKey()`, иначе пары с разделителем в первом поле сливаются |
| K3 | Заголовок, повторённый внутри выгрузки, и пустая ключевая ячейка — отказ до записи, как в случаях 9–11 |
| K5 | Байт-точную фикстуру с CRLF хранить с `.gitattributes -text` рядом: правило репозитория `* text=auto eol=lf` иначе молча нормализует её при коммите, и закреплённый sha256 совпадёт только в той копии, где файл создали |
| K4 | Глоссы, начинающиеся с `-`, при выгрузке в Excel получают апостроф (A1); для датасета с суффиксальными глоссами (`-ness`) это регулярный случай |

**SanskritLexicography.** Опора: `csl-devanagari` — `to_devanagari.py` → `to_slp1.py`, расхождения в `diff/<dict>.txt`.

| Случай | Как переносить |
|---|---|
| S1 | Не строить проверку Devanagari на паре NFC/NFD: для основного блока знаков гласных она пустая. Реальные векторы — `ऩ ऱ ऴ` и буквы с нуктой, которые NFC разбивает на основу + `़` |
| S2 | Транслитерированные ключи (IAST, HK) нормализовать до сравнения: `vidyā` в NFC и NFD — разные байты, один ключ |
| S3 | Любой PHP-инструмент, читающий CSV/TSV через `str_getcsv`/`fgetcsv` без явного `$escape`, унаследует O2 (проверялось только на PHP 8.6) |
| S4 | Любой загрузчик, который режет текст на строки до парсинга CSV, унаследует D2 |

## 2. Предлагаемый раздел SKILL.md для agents-skills

Текст для включения человеком; общий файл не редактировался.

```markdown
## SRS round-trip integrity check

Проверяет, что экспорт → импорт → повторный экспорт не меняет значения, направление и историю.

Команды (из корня Systema-Sanscriticum):

    vendor/bin/phpunit --order-by=random --random-order-seed=128 \
      tests/Feature/Srs/SrsCardCsvRoundtripIntegrityTest.php \
      tests/Feature/StartChteniya/CohortSrsDeckRoundtripIntegrityTest.php
    bash tests/fixtures/srs-roundtrip/mutation_check.sh
    python3 tests/fixtures/srs-roundtrip/generate.py --check

Пример: поменять в SrsCardImporter::getColumns() guess для «Направление» — CSV-сюита краснеет,
TSV-сюита остаётся зелёной. Склеить ключ в StartChteniyaSrsDeck::cardKey() в pack|lemma — наоборот.

Ограничения:
- только синтетические фикстуры и SQLite; боевой фид и MySQL не проверяются;
- 10 записей CSV помечены в фикстуре как `expect` и после round-trip меняются по известным причинам
  (FormulaGuard, trim в ImportColumn) — это характеризация, а не одобрение;
- две проверки с именем test_characterisation_* фиксируют дефекты D1 и D2; при исправлении их переворачивают;
- Devanagari NFC/NFD: знаки гласных не разлагаются, вектор — ऩ/ऩ и буквы с нуктой.
- фикстуры с CRLF держать с `.gitattributes -text`, иначе Git нормализует их и sha256 разъедется;
```
