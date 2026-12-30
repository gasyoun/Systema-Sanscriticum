# Metadoc — SRS_ROUNDTRIP_INTEGRITY_2026-12-27.md

_Created: 27-12-2026 · Last updated: 27-12-2026_

| Field | Value |
|---|---|
| Purpose | Отчёт H9300: сохранность значений, направления и истории 100 SRS-записей при экспорт → импорт → повторный экспорт; таблица ожидаемых результатов, находки, матрица мутаций |
| Audience | MG (решения §6); независимый верификатор H9300; агенты, правящие SRS-импорт |
| Provenance | Handoff H9300 (проверка PR #5768 и #5765); тесты `SrsCardCsvRoundtripIntegrityTest`, `CohortSrsDeckRoundtripIntegrityTest` |
| Companion fixtures | `tests/fixtures/srs-roundtrip/` — `generate.py --check`, `mutation_check.sh` |
| Appendix | `SRS_ROUNDTRIP_INTEGRITY_PORTABLE_CASES_2026-12-27.md` — переносимые случаи Kosha / SanskritLexicography, раздел SKILL.md |

## Improvement backlog

1. После рулинга X1/D1/D2/A1/A2 перевернуть characterization-тесты и убрать `expect` из фикстуры.
2. Повторить на PHP 8.3 (боевой базлайн приложения) и на MySQL — в отчёте только PHP 8.6 + SQLite.
3. Правило репозитория: байт-точные текстовые фикстуры требуют `.gitattributes -text` — сегодня оно есть только в каталоге этой проверки.
4. Прогнать `/sokratil` по тексту отчёта — при исполнении не применялся (лимит времени).

## Limitations

- Только синтетические данные и SQLite in-memory; боевой фид не запускался.
- Ожидаемые значения TSV получены независимым разбором фикстуры тем же stdlib-парсером `str_getcsv`, что и команда.
- Переносимые случаи для Kosha и SanskritLexicography описаны, но не проверялись кодом в тех репозиториях.

## Revision history

| Date | Change |
|---|---|
| 27-12-2026 | Initial (H9300) |

_к.ф.н. М.Ю. Гасунс_
