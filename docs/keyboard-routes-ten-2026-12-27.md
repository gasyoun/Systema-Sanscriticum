# Клавиатурный фокус на десяти маршрутах: повторяемые проверки Playwright (H9302)

_Created: 27-12-2026 · Last updated: 27-12-2026_

_Dr. Mārcis Gasūns_

Handoff: [H9302](https://github.com/gasyoun/Uprava/blob/main/handoffs/H9302-Codex_Systema-Sanscriticum_keyboard-regression_23.12.26.md) · тесты — [Systema#6444](https://github.com/gasyoun/Systema-Sanscriticum/pull/6444) (слит) · отчёт и результаты — [#6445](https://github.com/gasyoun/Systema-Sanscriticum/pull/6445). Код проверки измерен на aabc0d43e3df; в `main` те же файлы — [74d87f357530](https://github.com/gasyoun/Systema-Sanscriticum/commit/74d87f3575306d106038beb919c10d744668bb79), база `origin/main` [a806c2759aaa](https://github.com/gasyoun/Systema-Sanscriticum/commit/a806c2759aaab7ce0017a70badbad6da66ca6c28). Отчёт точечный к этому SHA.

## Что сделано

- Проверка: [tests/Browser/keyboard-routes-ten.spec.mjs](https://github.com/gasyoun/Systema-Sanscriticum/blob/74d87f3575306d106038beb919c10d744668bb79/tests/Browser/keyboard-routes-ten.spec.mjs) — 10 маршрутов × 3 ширины (обход Tab и Shift+Tab), три сценария на 390 и 1280 px, замена карточки Lila: **72 строк результата**. Примитивы страницы и сценарии: [tests/Browser/helpers/](https://github.com/gasyoun/Systema-Sanscriticum/blob/74d87f3575306d106038beb919c10d744668bb79/tree/tests/Browser/helpers).
- Рендер офлайн: [tests/Browser/fixtures/keyboard-routes-ten-fixture.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/74d87f3575306d106038beb919c10d744668bb79/tests/Browser/fixtures/keyboard-routes-ten-fixture.php) — настоящий HTTP-кернел, SQLite `:memory:` с миграциями, один синтетический студент, одна синтетическая посадочная; same-origin GET отвечается из памяти и `public/`, остальное блокируется.
- Полные результаты: [results.json](https://github.com/gasyoun/Systema-Sanscriticum/blob/b3f6b97dc0f8986227ae3a5a83f8d00356a9ba79/docs/keyboard-routes-ten-2026-12-27/results.json) и [results.mutation.json](https://github.com/gasyoun/Systema-Sanscriticum/blob/b3f6b97dc0f8986227ae3a5a83f8d00356a9ba79/docs/keyboard-routes-ten-2026-12-27/results.mutation.json) (последовательность фокуса, статусы и детали всех проверок); табличные виды — `results.md`, `results.mutation.md` — рядом, в [docs/keyboard-routes-ten-2026-12-27/](https://github.com/gasyoun/Systema-Sanscriticum/tree/b3f6b97dc0f8986227ae3a5a83f8d00356a9ba79/docs/keyboard-routes-ten-2026-12-27).

## Prior answers и отклонённые подходы

- [H9147](https://github.com/gasyoun/Uprava/blob/main/handoffs/archive/H9147-Codex_Systema-Sanscriticum_behavioral-regression-ten_19.12.26.md) ([Systema#6412](https://github.com/gasyoun/Systema-Sanscriticum/pull/6412)) — десять phpunit-регрессий с повторным внесением дефекта, включая матрицу прав архива; не повторяется.
- Действующие `tests/Browser/*.spec.mjs`: `Shift+Tab` используют ещё 6 spec, каждый — точечная проверка одного контрола; сквозного обхода порядка Tab маршрута нет.
- `REUSE_INDEX.md` §1/§4 (Uprava) и `FINDINGS.md` (Systema): готового обходчика порядка Tab и измерителя контраста фокуса нет — примитивы написаны в `helpers/`.
- **Отклонено:** живой сервер с базой в стиле `tests/Browser/smoke.mjs` (нужны `.env`, база, сессия); сборка HTML из Blade в тесте, как `cabinet-message-button-focus` (теряется живой порядок Tab); правки продукта в этой ветке (edit scope).

## Маршруты: URL, роль, ожидаемый конечный элемент

| ID | URL | Роль | Маршрут | Конечный элемент Tab, 320 px | 390 px | 1280 px |
|---|---|---|---|---|---|---|
| S1 | `/dvaram` | student | Личный кабинет | button "Принять аналитику" | button "Принять аналитику" | button "Принять аналитику" |
| S2 | `/dvaram/help` | student | Как пользоваться | button "Принять аналитику" | button "Принять аналитику" | button "Принять аналитику" |
| S3 | `/dvaram/faq` | student | Вопросы и ответы | button "Принять аналитику" | button "Принять аналитику" | button "Принять аналитику" |
| S4 | `/messages` | student | Уведомления и рассылки | button "Принять аналитику" | button "Принять аналитику" | button "Принять аналитику" |
| S5 | `/dvaram/koloda` | student | Карточки | button "Принять аналитику" | button "Принять аналитику" | button "Принять аналитику" |
| P1 | `/` | guest | Главная | button#scw-toggle "Открыть чат с поддержкой" | button#scw-toggle "Открыть чат с поддержкой" | button#scw-toggle "Открыть чат с поддержкой" |
| P2 | `/login` | guest | Вход | button "Принять аналитику" | button "Принять аналитику" | button "Принять аналитику" |
| P3 | `/materialy` | guest | Материалы | button "Принять аналитику" | button "Принять аналитику" | button "Принять аналитику" |
| P4 | `/h9302-promo-heroes` | guest | Промо-лендинг (PR 5208, 5309) | button "Принять аналитику" | button "Принять аналитику" | button "Принять аналитику" |
| P5 | `/lectures/sakralnaia-geografiia-indii-1-040326/` | guest | Лекция, ссылки на слайды (PR 5214) | a "Слайд 30. Детали ритуала тарпаны: большой палец," | a "Слайд 30. Детали ритуала тарпаны: большой палец," | a "Слайд 30. Детали ритуала тарпаны: большой палец," |
| L1 | `/lila/table/masc-i-nominative/` | guest | Таблица Lila, замена карточки (PR 5774) | — | — | — |

Конечный элемент — последний перед выходом фокуса из документа. На S1–S5 и P2–P4 это кнопка баннера согласия «Принять аналитику» на всех трёх ширинах (первый визит, согласие не сохранено). P1: button#scw-toggle "Открыть чат с поддержкой". P5: a "Слайд 30. Детали ритуала тарпаны: большой палец,". Ожидания — `EXPECTED_LAST` спецификации; на главной допустимы оба конечных элемента (кнопка чата появляется сторонним скриптом).

## Результаты

Чистый прогон: **PASS 31 · FAIL 22 · N/A 19 · ERROR 0 · BLOCKED 0 = 72**. 60 строк — три сценария на 390 и 1280 px (10 маршрутов × 2 ширины × 3 сценария), 10 строк обхода на 320 px, 2 строки Lila (390 и 1280 px). (статусы по проверкам — в results.md).

| ID | 320 px | 390 px | 1280 px |
|---|---|---|---|
| S1 | FAIL · — · — | FAIL · PASS · N/A | FAIL · PASS · N/A |
| S2 | FAIL · — · — | FAIL · PASS · N/A | PASS · PASS · N/A |
| S3 | FAIL · — · — | FAIL · PASS · N/A | PASS · PASS · N/A |
| S4 | FAIL · — · — | FAIL · PASS · N/A | PASS · PASS · N/A |
| S5 | FAIL · — · — | FAIL · PASS · N/A | PASS · PASS · N/A |
| P1 | FAIL · — · — | FAIL · FAIL · N/A | FAIL · PASS · N/A |
| P2 | FAIL · — · — | FAIL · PASS · N/A | FAIL · PASS · N/A |
| P3 | PASS · — · — | PASS · PASS · N/A | FAIL · PASS · N/A |
| P4 | PASS · — · — | PASS · PASS · FAIL | FAIL · PASS · N/A |
| P5 | PASS · — · — | PASS · PASS · N/A | FAIL · PASS · N/A |
| L1 | — | PASS | PASS |


## Доказано зелёным (guards прогона по умолчанию)

- **Закрытые контейнеры (PR 5208, 5309):** остановок фокуса внутри `aria-hidden`, `inert` или `visibility:hidden` — 0 на всех 30 обходах. Закрытая панель вне вьюпорта — `offscreen` ниже.
- **Ссылка на слайд (PR 5214):** Meta+Enter на `#slide-2` лекции — 390 px PASS; 1280 px PASS (click defaultPrevented=false, new page opened=true, current tab URL unchanged=true).
- **Замена карточки Lila (PR 5774):** 390 px PASS; 1280 px PASS (Card c1 replaced card c0=true, the first card is back in the pool=true, document.activeElement=td <td class="fillable").
- **Контракт обхода:** BLOCKED 0, ERROR 0; возврат Tab за последним элементом на первый, Shift+Tab с первого на последний, обратный обход повторяет прямой, конечный элемент равен `EXPECTED_LAST`: FAIL по `wrap`, `wrap-shift-tab`, `shift-tab`, `last-element`, `active-after-load` — 2 (P5 @ 1280).
- **Кнопка отправки:** S1@1280 — Enter submits the form (POST /logout, intercepted offline) — the in-place state is not applicable.

## Сбои с трассировкой (измерено, не исправлено)

Полный текст каждой FAIL-строки и последовательность фокуса — в results.json.

- FAIL-проверки, не названные в перечне ниже и в guards: нет.

Дефекты продукта (отчёт, а не правка: решение за человеком):

1. **Закрытая мобильная навигация кабинета остаётся в порядке Tab на 320 и 390 px** — 10 обходов из 10; в каждом 11 остановок за вьюпортом: Focus stops outside the viewport without a visible label: a "ОРСLMS"; a "Кабинет"; a "Расписание"; a "Записи открытых уроков". Прямым просмотром `document.activeElement`: первый останов — кнопка-«крест» закрытой панели (`focus:outline-none`), далее логотип и десять ссылок сайдбара за краем экрана (x = −198 и −264 px); класс дефекта как в PR 5208/5309.
2. **Остановки за вьюпортом вне кабинета** — P4 @ 1280: Focus stops outside the viewport without a visible label: input "Я даю согласие на получение рассылки"; a "публичной оферты".
3. **Выдвижные панели промо-героев не управляются с клавиатуры** (`new_paribok_hero`, `new_hero_with_form`), P4 @ 390: фокус не входит в открытую панель — 2 FAIL, Escape не закрывает — 2 FAIL.
4. **На `/login` порядок Tab не выпускает фокус из документа** — P2 @ 320/390/1280: 10 stops, the focus never leaves the document.
5. **Видимое текстовое поле главной недостижимо по Tab** — P1 @ 390; на 320 и 1280 px то же поле достижимо.
6. **Нет индикатора фокуса** (ни контура, ни тени) — 14 строк: S1, S2, S3, S4, S5 @ 320/390; S1, P1, P3, P4 @ 1280; No outline and no box-shadow on: button; button "Мои курсы"; button "Словари"; button "Мои оплаты".
7. **Контраст контура фокуса ниже 3:1** — 3 строки: P1 @ 320/390/1280; a "Посмотреть занятие и выбрать первый шаг →" 2.97:1.
8. **Контраст рамки поля формы ниже 3:1** — 10 строк: S1, P1, P2 @ 320/390; S1, P1, P2, P4 @ 1280. По маршрутам: S1 — input "Личная ссылка-приглашение" 1.18:1; P1 — input "you@example.com" 2.35:1; P2 — input#password "ПАРОЛЬ" 1.18:1; input#password "ПАРОЛЬ" 1.22:1; P4 — input#hero-name-input "Имя и фамилия" 1.18:1; input "+7 999 000-00-00" 1.18:1; input "mail@example.com" 1.18:1; input "@username или ссылка" 1.18:1.

## Негативный контроль (по требованию верификатора)

`KEYBOARD_ROUTES_MUTATION=hidden-field`: в обслуживаемую копию `/login` добавляется скрипт, который выносит поле входа за вьюпорт и прячет его подпись; страница и `resources/` не тронуты. Прогон должен быть красным (rc≠0). Обнаружено на P2: 6 — 320 px active-after-load; 320 px offscreen; 390 px active-after-load; 390 px offscreen; 1280 px active-after-load; 1280 px offscreen. Счёт мутантного прогона: PASS 32 · FAIL 21 · N/A 19 · ERROR 0 = 72.

P5@1280: 174 остановки в чистых прогонах v10 и v11, полностью (243) — в v9 и в мутантных. Прогоны 27-12-2026 (код v9 — 5fbf75568, v10 — 6e9fd0151, v11 — aabc0d43e3df): по 72 строки, ERROR 0, rc чистый/мутантный 0/1.

## Рецепт верификатора (независимая сессия, тот же SHA)

Окружение прогона: macOS 27.2.1, Google Chrome 159.0.8154.113 через `CHROMIUM_PATH`, node 26.14.0, Playwright 1.65.1 из `package-lock.json`, `/opt/homebrew/opt/php@8.3/bin/php` (8.3.33). Штатный `php` этой машины — 8.6.0, не использовать. Один прогон — 3–6 минут в зависимости от загрузки машины.

```bash
TESTS=74d87f3575306d106038beb919c10d744668bb79   # коммит с кодом проверки; база a806c2759aaab7ce0017a70badbad6da66ca6c28
WT=~/Documents/GitHub-worktrees/Systema-Sanscriticum/systema-h9302-verify
git -C ~/Documents/GitHub/Systema-Sanscriticum fetch origin
git -C ~/Documents/GitHub/Systema-Sanscriticum worktree add --detach "$WT" "$TESTS"
cd "$WT"
# vendor: локальная копия, не символическая ссылка
cp -Rc ~/Documents/GitHub/Systema-Sanscriticum/vendor ./vendor
# автозагрузка должна указывать в ЭТО дерево; иначе composer dump-autoload
php -r 'require "vendor/autoload.php"; echo (new ReflectionClass("App\\Console\\Kernel"))->getFileName(), PHP_EOL;'
npm ci && npm run build
export PHP_BINARY=/opt/homebrew/opt/php@8.3/bin/php
export CHROMIUM_PATH="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"
# 1) чистый прогон: rc=0, FAIL-строки как в разделе «Сбои»
KEYBOARD_ROUTES_OUT=build/keyboard-routes node --test tests/Browser/keyboard-routes-ten.spec.mjs
# 2) негативный контроль: ожидание rc≠0, «Negative control hidden-field: N detected failures on P2»
KEYBOARD_ROUTES_OUT=build/keyboard-routes KEYBOARD_ROUTES_MUTATION=hidden-field node --test tests/Browser/keyboard-routes-ten.spec.mjs
# 3) после правок продукта: rc=0
KEYBOARD_ROUTES_STRICT=1 node --test tests/Browser/keyboard-routes-ten.spec.mjs
```

Расхождение с таблицами выше = INCONCLUSIVE для этого пункта; кроме P5@1280 — там допустимы оба исхода строки обхода (нестабильность измерения, раздел «Ограничения»).

## Ограничения и непроверенное

- Строк ERROR и BLOCKED в чистом прогоне: 0.
- `offscreen` — эвристика (остановка вне вьюпорта после `scrollIntoView` без видимой подписи); `indicator` учитывает только контур и тень, `indicator-contrast` — только сплошной контур.
- `button-activation` берёт первую видимую кнопку маршрута; без `aria-expanded`/`aria-pressed` подтверждается только сохранение фокуса, кнопка отправки — перехваченным запросом, иная кнопка, уводящая со страницы, — N/A. Доступное имя элементов не меряется.
- Диалоги описаны вручную для S1 и P4; на остальных маршрутах Escape — N/A, найденные сканом маркеры диалогов не проверены.
- Баннер согласия не отключался. `last-element` залочен по этому прогону, а не по стандарту.
- **Нестабильность измерения, не дефект продукта (причина не установлена):** обход P5@1280 оборвался на 174 остановках из 243; в параллельном мутантном прогоне того же кода прошёл полностью, ожидание спокойного DOM не сняло эффект. `last-element`, `wrap`, `wrap-shift-tab` здесь не считать дефектом продукта: в guards их нет, rc не меняют.
- Независимый повтор другой сессией не выполнен: VERIFY открыта, класс data не закрыт.

## Delivery

- **Changed:** четыре новых файла тестов (spec, два helper, фикстура), этот отчёт с metadoc, сгенерированные результаты, строка в `.token-gate-ignore`.
- **Unchanged:** весь `app/`, `resources/`, `routes/`, конфиги, `public/`, существующие spec; чужие патчи не дублировались.
- **Checks:** `node --check` — PASS; чистый прогон — PASS 31 · FAIL 22 · N/A 19 · ERROR 0, rc=0; мутантный прогон — красный, 6 срабатываний на P2, rc≠0.
- **Risks:** `EXPECTED_LAST` привязаны к макету этого SHA; правка макета требует перемерить.
- **Inspect:** верификатору — «Рецепт верификатора», затем results.json.

## Остатки

- @DO: исправить дефекты 1–8 в продукте (отдельная единица работы); критерий — `KEYBOARD_ROUTES_STRICT=1` даёт rc=0 на десяти маршрутах.
- @DO: разобрать нестабильность обхода P5@1280 (лекция): что перестраивается на странице во время обхода; критерий — пять прогонов подряд дают полный обход.
- @DO: независимая верификация другой сессией по рецепту; по её PASS закрыть H9302 (класс data). PR сливает человек.

_Dr. Mārcis Gasūns_
