# PRACTICE_ARIY_ARCHIVE_ACCESS_MATRIX_RU.meta.md — метадок о `PRACTICE_ARIY_ARCHIVE_ACCESS_MATRIX_RU`

_Created: 19-12-2026 · Last updated: 19-12-2026_

Метадок-компаньон к [`PRACTICE_ARIY_ARCHIVE_ACCESS_MATRIX_RU.md`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/PRACTICE_ARIY_ARCHIVE_ACCESS_MATRIX_RU.md) — держит контекст вокруг документа (назначение, провенанс, ограничения), не пересказывая его содержание.

## Предмет

- **Ссылка на документ:** [`PRACTICE_ARIY_ARCHIVE_ACCESS_MATRIX_RU.md`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/PRACTICE_ARIY_ARCHIVE_ACCESS_MATRIX_RU.md)
- **Назначение:** учебная русская практика по регрессии PR #4837 (Арий и allowlist архива): прогноз, ключ ответа на восемь клеток, команды воспроизведения и мутационная проверка.
- **Аудитория:** агент/инженер, разбирающий правило доступа к архиву записей; новый участник перед правками `ClubEntitlement` / `TopArchiveAllowlist`.
- **Формат/контракт:** конспект практики на дату `0ca6f3da328d98c3bcdbd13aa7790006c8a77f05`; код продакшена не меняет, только описывает и проверяет тестом.

## Провенанс

- **Документ создан:** 19-12-2026, H9129, DeepSeek v4.1 Flash (openrouter/deepseek/deepseek-v4.1-flash).
- **Мотивирующий PR:** https://github.com/gasyoun/Systema-Sanscriticum/pull/4837 (коммит `9e00b87ef61e21abc381eb4f965bcafc2d6aff3d`).
- **Следующее упрочнение:** при изменении правил allowlist или тиров обновить ключ ответа и тест тем же PR.

## Известные ограничения

- Покрыт только контур `membership_three_tier_offer = ON`; легаси-контур `OFF` остается за `TopArchiveAllowlistTest`.
- Ожидания выведены из текущего кода и зафиксированы до запуска; независимая проверка другим агентом не выполнялась.
