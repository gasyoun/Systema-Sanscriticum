# keyboard-routes-ten-2026-12-27 — metadoc

Companion metadoc for [`keyboard-routes-ten-2026-12-27.md`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/keyboard-routes-ten-2026-12-27.md) — отчёт H9302: повторяемые проверки Playwright клавиатурного фокуса на десяти маршрутах Systema (пять кабинета, пять публичных), 72 строки результата на одном SHA, с негативным контролем «фокус на скрытом поле».

_Created: 27-12-2026 · Last updated: 27-12-2026_

- **Owner:** Systema-Sanscriticum · docs/
- **Producer:** handoff [H9302](https://github.com/gasyoun/Uprava/blob/main/handoffs/H9302-Codex_Systema-Sanscriticum_keyboard-regression_23.12.26.md), исполнитель GLM-5.4 (zai-coding-plan/glm-5.4); код проверки — [`tests/Browser/keyboard-routes-ten.spec.mjs`](https://github.com/gasyoun/Systema-Sanscriticum/blob/74d87f3575306d106038beb919c10d744668bb79/tests/Browser/keyboard-routes-ten.spec.mjs) с двумя helper и офлайн-фикстурой
- **Inputs:** существующие страницы этого SHA, рендер через настоящий HTTP-кернел на SQLite `:memory:`; синтетические данные, без сети, отправок, деплоя и слияния
- **Consumers:** независимая сессия-верификатор (рецепт внутри отчёта); GTD-остатки по найденным дефектам продукта
- **Refresh:** по новому main SHA — перегнать матрицу и перелочить `EXPECTED_LAST`; отчёт точечный к SHA

_Dr. Mārcis Gasūns_
