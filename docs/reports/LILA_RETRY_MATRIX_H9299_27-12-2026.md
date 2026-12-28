# H9299 — матрица восстановления упражнений Лилы: 10 × 7

_Created: 27-12-2026 · Last updated: 27-12-2026_

**Статус:** результат исполнительной сессии (GLM 5.4, `zai-coding-plan/glm-5.4`, opencode). **Не PASS верификатора:** класс handoff — data (H4358), ✅ только после повтора независимой сессии в разделе `## Verifier` handoff. Прод, отправки, слияние и деплой не тронуты: синтетическая статическая выдача, только чтение `public/lila`.

## Итог

Матрица **10 упражнений × 7 проверок = 70 ячеек: PASS 61, FAIL 0, N/A 9**. Обработано 61 из 70; девять ячеек N/A — у трёх упражнений с пропусками условие встроено в документ, отдельного ресурса данных нет. Дополнительно `cloze-root-rank` (тот же контракт, в число 70 не входит): **PASS 7, FAIL 0, N/A 0**. TAP полного прогона: tests 77, pass 68, fail 0, skipped 9, код выхода 0.

## Что проверяет каждая ячейка

Здоровая загрузка → подмена одного ресурса → перезагрузка → ровно одно локализованное сообщение об ошибке и ровно одна кнопка «Повторить загрузку» с одним обработчиком → Tab до кнопки → Enter → ресурс возвращён, то же число карточек или полей, Reset, ни одного POST.

| # | Проверка | Подмена |
|---|---|---|
| 1 | HTTP 503 данных | скрипт данных отвечает 503 |
| 2 | пустые данные | скрипт данных отдаёт пустые наборы |
| 3 | невалидный JSON | вместо скрипта — JSON-документ ошибки |
| 4 | сбой движка | `engine.js` отвечает 503 |
| 5 | два сбоя подряд | первый Enter снова попадает на 503, второй — на исправный ресурс |
| 6 | сохранение языка | EN там, где он есть (иначе язык документа) — до, во время и после сбоя |
| 7 | восстановление по Enter | Tab → Enter → одна навигация → Reset с клавиатуры |

## Матрица — 10 × 7

Десять упражнений трёх проверенных PR и их ближайший сосед с уже существующей проверкой повтора (PR 5372, 5346, 5356, #5033); спецификация имён не приводит — выбор зафиксирован в реестре теста. URL каждой строки = `http://lila.test` + путь.

| # | Упражнение | Путь | Проверка | Результат | Доказательство |
|---|---|---|---|---|---|
| 1 | `varnamala-pilot` | `/lila/varnamala/pilot/` | HTTP 503 данных | **PASS** | Tab 3 · nav 1 · 10→10 · буква 2 выбрана |
| 2 | `varnamala-pilot` | `/lila/varnamala/pilot/` | пустые данные | **PASS** | Tab 3 · nav 1 · 10→10 · буква 2 выбрана |
| 3 | `varnamala-pilot` | `/lila/varnamala/pilot/` | невалидный JSON | **PASS** | Tab 3 · nav 1 · 10→10 · буква 2 выбрана |
| 4 | `varnamala-pilot` | `/lila/varnamala/pilot/` | сбой движка | **PASS** | Tab 3 · nav 1 · 10→10 · буква 2 выбрана |
| 5 | `varnamala-pilot` | `/lila/varnamala/pilot/` | два сбоя подряд | **PASS** | Tab 3 · nav 1 · 10→10 · буква 2 выбрана |
| 6 | `varnamala-pilot` | `/lila/varnamala/pilot/` | сохранение языка | **PASS** | Tab 3 · nav 1 · 10→10 · буква 2 выбрана |
| 7 | `varnamala-pilot` | `/lila/varnamala/pilot/` | восстановление по Enter | **PASS** | Tab 3 · nav 1 · 10→10 · буква 2 выбрана |
| 8 | `roots-top-25` | `/lila/roots/top-25/` | HTTP 503 данных | **PASS** | Tab 2 · nav 1 · 50→50 · Reset 50 |
| 9 | `roots-top-25` | `/lila/roots/top-25/` | пустые данные | **PASS** | Tab 2 · nav 1 · 50→50 · Reset 50 |
| 10 | `roots-top-25` | `/lila/roots/top-25/` | невалидный JSON | **PASS** | Tab 2 · nav 1 · 50→50 · Reset 50 |
| 11 | `roots-top-25` | `/lila/roots/top-25/` | сбой движка | **PASS** | Tab 2 · nav 1 · 50→50 · Reset 50 |
| 12 | `roots-top-25` | `/lila/roots/top-25/` | два сбоя подряд | **PASS** | Tab 2 · nav 1 · 50→50 · Reset 50 |
| 13 | `roots-top-25` | `/lila/roots/top-25/` | сохранение языка | **PASS** | Tab 2 · nav 1 · 50→50 · Reset 50 |
| 14 | `roots-top-25` | `/lila/roots/top-25/` | восстановление по Enter | **PASS** | Tab 2 · nav 1 · 50→50 · Reset 50 |
| 15 | `roots-top-50` | `/lila/roots/top-50/` | HTTP 503 данных | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 16 | `roots-top-50` | `/lila/roots/top-50/` | пустые данные | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 17 | `roots-top-50` | `/lila/roots/top-50/` | невалидный JSON | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 18 | `roots-top-50` | `/lila/roots/top-50/` | сбой движка | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 19 | `roots-top-50` | `/lila/roots/top-50/` | два сбоя подряд | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 20 | `roots-top-50` | `/lila/roots/top-50/` | сохранение языка | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 21 | `roots-top-50` | `/lila/roots/top-50/` | восстановление по Enter | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 22 | `roots-top-100` | `/lila/roots/top-100/` | HTTP 503 данных | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 23 | `roots-top-100` | `/lila/roots/top-100/` | пустые данные | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 24 | `roots-top-100` | `/lila/roots/top-100/` | невалидный JSON | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 25 | `roots-top-100` | `/lila/roots/top-100/` | сбой движка | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 26 | `roots-top-100` | `/lila/roots/top-100/` | два сбоя подряд | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 27 | `roots-top-100` | `/lila/roots/top-100/` | сохранение языка | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 28 | `roots-top-100` | `/lila/roots/top-100/` | восстановление по Enter | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 29 | `ligatures-top-10` | `/lila/ligatures/top-10/` | HTTP 503 данных | **PASS** | Tab 4 · nav 1 · 20→20 · Reset 20 |
| 30 | `ligatures-top-10` | `/lila/ligatures/top-10/` | пустые данные | **PASS** | Tab 4 · nav 1 · 20→20 · Reset 20 |
| 31 | `ligatures-top-10` | `/lila/ligatures/top-10/` | невалидный JSON | **PASS** | Tab 4 · nav 1 · 20→20 · Reset 20 |
| 32 | `ligatures-top-10` | `/lila/ligatures/top-10/` | сбой движка | **PASS** | Tab 4 · nav 1 · 20→20 · Reset 20 |
| 33 | `ligatures-top-10` | `/lila/ligatures/top-10/` | два сбоя подряд | **PASS** | Tab 4 · nav 1 · 20→20 · Reset 20 |
| 34 | `ligatures-top-10` | `/lila/ligatures/top-10/` | сохранение языка | **PASS** | Tab 4 · nav 1 · 20→20 · Reset 20 |
| 35 | `ligatures-top-10` | `/lila/ligatures/top-10/` | восстановление по Enter | **PASS** | Tab 4 · nav 1 · 20→20 · Reset 20 |
| 36 | `ligatures-top-200` | `/lila/ligatures/top-200/` | HTTP 503 данных | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 37 | `ligatures-top-200` | `/lila/ligatures/top-200/` | пустые данные | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 38 | `ligatures-top-200` | `/lila/ligatures/top-200/` | невалидный JSON | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 39 | `ligatures-top-200` | `/lila/ligatures/top-200/` | сбой движка | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 40 | `ligatures-top-200` | `/lila/ligatures/top-200/` | два сбоя подряд | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 41 | `ligatures-top-200` | `/lila/ligatures/top-200/` | сохранение языка | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 42 | `ligatures-top-200` | `/lila/ligatures/top-200/` | восстановление по Enter | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 43 | `ligatures-top-50` | `/lila/ligatures/top-50/` | HTTP 503 данных | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 44 | `ligatures-top-50` | `/lila/ligatures/top-50/` | пустые данные | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 45 | `ligatures-top-50` | `/lila/ligatures/top-50/` | невалидный JSON | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 46 | `ligatures-top-50` | `/lila/ligatures/top-50/` | сбой движка | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 47 | `ligatures-top-50` | `/lila/ligatures/top-50/` | два сбоя подряд | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 48 | `ligatures-top-50` | `/lila/ligatures/top-50/` | сохранение языка | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 49 | `ligatures-top-50` | `/lila/ligatures/top-50/` | восстановление по Enter | **PASS** | Tab 2 · nav 1 · 20→20 · Reset 20 |
| 50 | `cloze-verb-fill` | `/lila/cloze/verb-fill/` | HTTP 503 данных | **N/A** | условие встроено в документ — ресурса данных нет |
| 51 | `cloze-verb-fill` | `/lila/cloze/verb-fill/` | пустые данные | **N/A** | условие встроено в документ — ресурса данных нет |
| 52 | `cloze-verb-fill` | `/lila/cloze/verb-fill/` | невалидный JSON | **N/A** | условие встроено в документ — ресурса данных нет |
| 53 | `cloze-verb-fill` | `/lila/cloze/verb-fill/` | сбой движка | **PASS** | Tab 2 · nav 1 · 11→11 · Reset 11 |
| 54 | `cloze-verb-fill` | `/lila/cloze/verb-fill/` | два сбоя подряд | **PASS** | Tab 2 · nav 1 · 11→11 · Reset 11 |
| 55 | `cloze-verb-fill` | `/lila/cloze/verb-fill/` | сохранение языка | **PASS** | Tab 2 · nav 1 · 11→11 · Reset 11 |
| 56 | `cloze-verb-fill` | `/lila/cloze/verb-fill/` | восстановление по Enter | **PASS** | Tab 2 · nav 1 · 11→11 · Reset 11 |
| 57 | `cloze-demonstrative-pronouns` | `/lila/cloze/demonstrative-pronouns/` | HTTP 503 данных | **N/A** | условие встроено в документ — ресурса данных нет |
| 58 | `cloze-demonstrative-pronouns` | `/lila/cloze/demonstrative-pronouns/` | пустые данные | **N/A** | условие встроено в документ — ресурса данных нет |
| 59 | `cloze-demonstrative-pronouns` | `/lila/cloze/demonstrative-pronouns/` | невалидный JSON | **N/A** | условие встроено в документ — ресурса данных нет |
| 60 | `cloze-demonstrative-pronouns` | `/lila/cloze/demonstrative-pronouns/` | сбой движка | **PASS** | Tab 2 · nav 1 · 12→12 · Reset 12 |
| 61 | `cloze-demonstrative-pronouns` | `/lila/cloze/demonstrative-pronouns/` | два сбоя подряд | **PASS** | Tab 2 · nav 1 · 12→12 · Reset 12 |
| 62 | `cloze-demonstrative-pronouns` | `/lila/cloze/demonstrative-pronouns/` | сохранение языка | **PASS** | Tab 2 · nav 1 · 12→12 · Reset 12 |
| 63 | `cloze-demonstrative-pronouns` | `/lila/cloze/demonstrative-pronouns/` | восстановление по Enter | **PASS** | Tab 2 · nav 1 · 12→12 · Reset 12 |
| 64 | `cloze-interrogative-accusative` | `/lila/cloze/interrogative-accusative/` | HTTP 503 данных | **N/A** | условие встроено в документ — ресурса данных нет |
| 65 | `cloze-interrogative-accusative` | `/lila/cloze/interrogative-accusative/` | пустые данные | **N/A** | условие встроено в документ — ресурса данных нет |
| 66 | `cloze-interrogative-accusative` | `/lila/cloze/interrogative-accusative/` | невалидный JSON | **N/A** | условие встроено в документ — ресурса данных нет |
| 67 | `cloze-interrogative-accusative` | `/lila/cloze/interrogative-accusative/` | сбой движка | **PASS** | Tab 2 · nav 1 · 16→16 · Reset 16 |
| 68 | `cloze-interrogative-accusative` | `/lila/cloze/interrogative-accusative/` | два сбоя подряд | **PASS** | Tab 2 · nav 1 · 16→16 · Reset 16 |
| 69 | `cloze-interrogative-accusative` | `/lila/cloze/interrogative-accusative/` | сохранение языка | **PASS** | Tab 2 · nav 1 · 16→16 · Reset 16 |
| 70 | `cloze-interrogative-accusative` | `/lila/cloze/interrogative-accusative/` | восстановление по Enter | **PASS** | Tab 2 · nav 1 · 16→16 · Reset 16 |

## Дополнительно — `cloze-root-rank`

Тот же контракт, семь проверок: **PASS 7, FAIL 0, N/A 0**. Построчные результаты — в [дополнительном файле](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/reports/lila_retry_matrix_h9299_supplementary.json).

## Отрицательный контроль: обработчик Retry убран

Тот же тест, но выдаваемая копия одного упражнения теряет строку `retry.addEventListener("click", …)`; файлы в `public/` не меняются.

| Цель | Доп. переменные | tests | pass | fail | skipped |
|---|---|---|---|---|---|
| `varnamala-pilot` | `LILA_RETRY_MATRIX_MUTATION=retry-handler-removed` | 7 | 0 | 7 | 0 |
| `cloze-verb-fill` | то же + `LILA_RETRY_MATRIX_MUTATION_TARGET=cloze-verb-fill` | 7 | 0 | 4 | 3 |

Код выхода обоих прогонов — 1; причина отказа в каждой обработанной ячейке — «AssertionError: the Retry button has exactly one click handler».

## Как воспроизвести

База `c7cfb5e4e7eda21ea0afec2d76ce3664254de1ea` (origin/main Systema-Sanscriticum на 27-12-2026), ветка `h9299-drain`. Среда: macOS arm64, Node v26.14.0, playwright 1.63.0 (devDependency репозитория), Chromium 159.0.8154.113 через `CHROMIUM_EXECUTABLE`.

```bash
npm ci && npx --no-install playwright install chromium
node --test tests/Browser/lila-exercise-retry-matrix.spec.mjs
LILA_RETRY_MATRIX_MUTATION=retry-handler-removed node --test --test-name-pattern=varnamala-pilot tests/Browser/lila-exercise-retry-matrix.spec.mjs
```

`LILA_RETRY_MATRIX_OUT=<каталог>` дописывает `results.json` и `results.md`. Авторский прогон шёл из рабочего дерева без `node_modules`: модуль `playwright` разрешён хуком загрузчика в `node_modules` основного клона (только чтение), Chromium — системный Google Chrome. Машинные результаты: [матрица 70](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/reports/lila_retry_matrix_h9299_results.json), [дополнительная строка и отрицательный контроль](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/reports/lila_retry_matrix_h9299_supplementary.json).

## Что показал прогон

- **Невалидный JSON.** Браузер разбирает JSON-документ как скрипт и выдаёт `Uncaught SyntaxError: Unexpected token ':'` с адресом подменённого файла — во всех восьми обработанных ячейках. Это ошибка самого подменённого файла; код страницы и движка не бросил ничего.
- **Два сбоя подряд.** Вторая ошибка подключается ровно как первая: одна кнопка, один обработчик.
- **Один Enter — одна навигация** во всех обработанных ячейках; после восстановления кнопки Retry не остаётся.
- **POST и внешняя сеть.** Маршрутизатор теста обрывает и записывает каждый запрос вне статической выдачи; за прогон обрывалось только это: `external https://unpkg.com/@rive-app/canvas@2.26.4/rive.js`; `not-issued /lila/gate.js`; `not-issued /lila/telemetry.js`. Ни одна ячейка не попыталась отправить не-GET запрос — это утверждение теста, а не наблюдение.
- **Ячейки N/A (9).** Три упражнения с пропусками грузят условие встроенным скриптом документа — отдельного ресурса данных нет, сбой данных вызвать нечем. Они проверены по движку, двум сбоям, языку и Enter. Нужна ли для встроенного условия отдельная модель отказа — решать человеку, здесь не решено.

## Сверка до начала работы

Строка реестра Uprava — `🟡 queued`, заявок и попыток нет; в Systema-Sanscriticum упоминаний H9299, открытых PR и веток нет. Uprava #9561 (пять спецификаций; его «матрица отказов» — про три инструмента Uprava) не пересекается. Uprava #9585 (`empty-state-contracts` — пустые состояния админки) вне области и не тронут. Пять прежних проверок повтора не переписаны — их приёмы вынесены в общий helper.

## Prior answers

- [REUSE_INDEX.md](https://github.com/gasyoun/Uprava/blob/main/REUSE_INDEX.md) §1: единственный браузерный актив — `tools/browser_profile_extract.py` (H4505, cookie/localStorage), к делу не относится; §4: хаба или карты по восстановлению упражнений нет. Готового актива нет — построен тонкий локальный helper.
- В Systema-Sanscriticum `REUSE_MAP.md` отсутствует, в [FINDINGS.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/FINDINGS.md) строк про playwright, retry, lila нет. Prior art — пять проверок `tests/Browser/lila-*-retry.spec.mjs` (PR 5372, 5346, 5356, #5033, коммит 055aedcfe); приёмы переиспользованы.

_к.ф.н. М.Ю. Гасунс_
