# Десять поведенческих регрессий с повторным внесением дефекта (H9147)

_Created: 27-12-2026 · Last updated: 27-12-2026_

_Dr. Mārcis Gasūns_

Handoff: [H9147](https://github.com/gasyoun/Uprava/blob/main/handoffs/H9147-Codex_Systema-Sanscriticum_behavioral-regression-ten_19.12.26.md) · SHA = `origin/main` [112fadbaa](https://github.com/gasyoun/Systema-Sanscriticum/commit/112fadbaac462c06b1b03c369c7bf1ef6f004e85) · Метод: для каждого теста — зелёный прогон на чистом main → обратная мутация production-кода (повторное внесение дефекта) одним коммитом → красный прогон → revert → зелёный контроль. Тестовые файлы не менялись; мутации вносились только в `app/`. Все прогоны — одноразовый worktree вне `GitHub/`, php **8.3.33**.

## Контекст и разведка (до работы)

- Пересечения исключены: браузерная пятёрка — [Uprava#9561](https://github.com/gasyoun/Uprava/pull/9561) (Playwright-сценарии доступа/ZIP), Git-тесты — [Uprava#9568](https://github.com/gasyoun/Uprava/pull/9568) (матрица CLAIMED worktree_gc в Uprava), соседние миссии H9149 (idempotency-audit) и H9152 (recovery-rehearsal). Здесь — только PHPUnit feature-тесты Systema на текущем main; ZIP-повтор на `local` ([Systema#4931](https://github.com/gasyoun/Systema-Sanscriticum/pull/4931)) включён.
- REUSE: аналогичного «десяти-регрессий» отчёта с повторным внесением дефекта в estate не найдено (REUSE_INDEX/FINDINGS/hubs); родственное — только сами фикс-PR перечисленных тестов.

## Окружение: ловушка php 8.6 (падение окружения, в зачёт не идёт)

Штатный `php` этой машины — 8.6.0: деprecation `ArraySessionHandler::validateId()` эскалируется Laravel-обработчиком в исключение и даёт **ложные красные** на 7 из 10 тестов (checkout, deposit, trial, recheck, marathon, recording, access, webhooks). На базлайне репо **php 8.3.33** все десять зелёные. Вердикт: падение окружения, не поведение — в доказательства не засчитывается, зафиксировано как ops-заметка.

## Матрица десяти циклов (все на SHA 112fadbaa)

| # | Тест | Контур | Обратная мутация (контрпример) | Наблюдаемый красный эффект |
|---|---|---|---|---|
| 1 | [GenerateCertificatesArchiveIdempotencyTest](https://github.com/gasyoun/Systema-Sanscriticum/blob/112fadbaac462c06b1b03c369c7bf1ef6f004e85/tests/Feature/GenerateCertificatesArchiveIdempotencyTest.php) | ZIP-повтор на `local` ([#4931](https://github.com/gasyoun/Systema-Sanscriticum/pull/4931)) | `app/Jobs/GenerateCertificatesArchive.php`: guard `if (Storage::disk('local')->exists(...))` → `if (! ...)` | Повторная доставка регенерирует архив вместо переиспользования: `Call to a member function output() on null` (job:152), `generatePdf` вызван — rc=2 |
| 2 | [CheckoutPriceTest](https://github.com/gasyoun/Systema-Sanscriticum/blob/112fadbaac462c06b1b03c369c7bf1ef6f004e85/tests/Feature/CheckoutPriceTest.php) | прайсинг/промокод | `PaymentController.php`: `$finalPrice = $promo->calculateDiscountedPrice($finalPrice);` → no-op | 2 падения: fixed-промо не даёт paid-доступ; percent: `5000.0 ≠ 4000` — скидка тихо потеряна (класс дефекта H071 #13) — rc=1 |
| 3 | [TochkaWebhookTest](https://github.com/gasyoun/Systema-Sanscriticum/blob/112fadbaac462c06b1b03c369c7bf1ef6f004e85/tests/Feature/Webhooks/TochkaWebhookTest.php) | подпись вебхука | `WebhookController.php`: `return response('Invalid signature', 401);` → `$decoded = (object) [];` | Мусорное тело и JWT чужим ключом принимаются: `200 ≠ 401` ×2 — rc=1 |
| 4 | [SchedulePostSenderTest](https://github.com/gasyoun/Systema-Sanscriticum/blob/112fadbaac462c06b1b03c369c7bf1ef6f004e85/tests/Feature/SchedulePostSenderTest.php) | дедуп рассылок | `SchedulePostSender.php`: `text_hash === $hash` → `!==` | 3 падения, вкл. `it_sends_and_remembers_hash`: `null is not null` — семантика «не шлём еженедельно» сломана — rc=1 |
| 5 | [ConditionalAccessGateExpiryTest](https://github.com/gasyoun/Systema-Sanscriticum/blob/112fadbaac462c06b1b03c369c7bf1ef6f004e85/tests/Feature/Access/ConditionalAccessGateExpiryTest.php) | expiry доступа (H4396) | `Payment.php`: `if (! config('features.conditional_access_expiry'))` → `if (true)` | 5 падений: истёкшее обещание снова даёт ключ `full`; overdue/cancelled/orphan отдают 200 вместо редиректа — rc=1 |
| 6 | [RecordingGateTest](https://github.com/gasyoun/Systema-Sanscriticum/blob/112fadbaac462c06b1b03c369c7bf1ef6f004e85/tests/Feature/Access/RecordingGateTest.php) | ворота видеопейлоада | `RecordingGateController.php`: из `$public` убран `$lesson->is_free` | Бесплатный урок гостю: `404` вместо embed-редиректа (изъятие бесплатного) — rc=1 |
| 7 | [TrialPurchaseTest](https://github.com/gasyoun/Systema-Sanscriticum/blob/112fadbaac462c06b1b03c369c7bf1ef6f004e85/tests/Feature/TrialPurchaseTest.php) | идемпотентность from-zoom | `ZoomLessonStore.php`: найденный урок обнуляется (`$lesson = null`) | n8n-фоллбек создаёт дубль урока: `2 ≠ 1` — rc=1 |
| 8 | [DepositTest](https://github.com/gasyoun/Systema-Sanscriticum/blob/112fadbaac462c06b1b03c369c7bf1ef6f004e85/tests/Feature/Deposit/DepositTest.php) | депозит без доступа | `Payment.php::processDeposit()`: добавлен `$this->grantAccess();` | «Депозит не должен добавлять пользователя в группы курса»: `1 ≠ 0` — rc=1 |
| 9 | [PlainPendingRecheckTest](https://github.com/gasyoun/Systema-Sanscriticum/blob/112fadbaac462c06b1b03c369c7bf1ef6f004e85/tests/Feature/PlainPendingRecheckTest.php) | hold-window чекаута | `PaymentController.php`: `if ($hasFreshPending)` → `if (false && ...)` | Второй заказ в 30-минутном окне создаётся: `Session is missing expected key [errors]` (две живые ссылки — класс TOCTOU) — rc=1 |
| 10 | [MarathonPaidCheckoutTest](https://github.com/gasyoun/Systema-Sanscriticum/blob/112fadbaac462c06b1b03c369c7bf1ef6f004e85/tests/Feature/MarathonPaidCheckoutTest.php) | цена заказа | `MarathonController.php`: `$amount = (float) config(...)` → `0.0` | Платёж создаётся с нулевой суммой: строка `payments` не совпала (`amount: 500`) — rc=1 |

Каждый цикл: базовый прогон зелёный (rc=0) → мутация коммитом `ai-wip: rev-mut N` → красный rc как в таблице → `git revert` → зелёный rc=0. Третий зелёный контроль доказывает, что красный вызван именно мутацией, а не деградацией окружения («падение окружения не засчитывается» — исключено конструктивно).

## Соответствие трёх состояний acceptance

- «Сбой до исправления» и «сбой после обратной мутации» — одно и то же состояние дефекта, продемонстрированное способом заголовка миссии: повторным внесением дефекта в исправленный main (воспроизводимо на одном SHA, в отличие от археологии по старым коммитам). Красный прогон = оба состояния.
- «Успех после» = базовый зелёный прогон на 112fadbaa.
- Revert-контроль — санити окружения.

## Разделение результатов

- **Натурные измерения:** все прогоны phpunit (rc, тексты падений, счётчики assertions) — исполнение команд, не модельные выводы.
- **Модельные суждения:** (а) отнесение каждого теста к охраняемому дефекту по комментариям исходника (H071 #13, H4396, H8245 и др.); (б) отождествление «сбоя до исправления» с повторным внесением; (в) классификация php 8.6-красных как падения окружения. Проверяемы по цитированным строкам кода.

## Рецепт верификатора (независимая сессия, тот же SHA)

```bash
SHA=112fadbaac462c06b1b03c369c7bf1ef6f004e85
WT=~/Documents/GitHub-worktrees/Systema-Sanscriticum/systema-h9147-verify
PHP=/opt/homebrew/opt/php@8.3/bin/php   # НЕ штатный php 8.6 — см. раздел ловушки
git -C ~/Documents/GitHub/Systema-Sanscriticum worktree add --detach "$WT" "$SHA"
cp -R ~/Documents/GitHub/Systema-Sanscriticum/vendor "$WT/vendor" && composer dump-autoload --working-dir="$WT" --quiet
cd "$WT"
# позитив на каждом из десяти файлов (ожидание: rc=0, OK/Tests без Failures):
$PHP vendor/bin/phpunit tests/Feature/GenerateCertificatesArchiveIdempotencyTest.php
# …и остальные девять файлов из таблицы.
# намеренная поломка — применить одну мутацию из таблицы (файл + старая→новая строка),
# закоммитить (ai-wip), прогнать файл (ожидание: rc≠0, эффект из таблицы), затем git revert.
```

Ожидание/факт по каждому пункту — колонки таблицы; расхождение = INCONCLUSIVE для этого пункта.

## Rejected approaches

- **Археология «до фикса»** (checkout старых коммитов): отклонено — невоспроизводимо на одном SHA и вне заголовка миссии «с повторным внесением дефекта».
- **Новые тесты**: отклонено — миссия требует переиспользовать существующие поведенческие тесты (кроме того, открытый PR #6302 ведёт CI-гейт реестра тестов).
- **Мутация тестовых файлов**: отклонено — дефект вносится только в production-код; тест — неизменный измерительный прибор.

## Delivery

- **Changed:** только этот отчёт (+metadoc). Production-код и тесты Systema не тронуты (мутации жили в одноразовых ai-wip-коммитах и от reverтены).
- **Unchanged:** все 10 тестовых файлов, весь `app/`, конфиги, маршруты.
- **Checks:** 10 × (базeline rc=0 → мутация rc∈{1,2} → revert rc=0), php 8.3.33, sqlite :memory:, SHA 112fadbaa — таблица выше.
- **Risks:** php 8.6 на этой машине даёт ложные красные 7 тестов (см. ловушку) — любой локальный прогон должен фиксировать версию PHP; в CI php-версия пинится workflow.
- **Inspect:** верификатору — раздел «Рецепт верификатора»; команды и ожидания в таблице.

## Execution

- Executor: GLM-5.3-Flash (zai-coding-plan/glm-5.3-flash), Orca worker; 27-12-2026, суммарно ~2ч (вкл. разблокировку exec-claim: авто-клейм координаторской сессии снят force-claim по прямому указанию координатора).
- Статус handoff: циклы выполнены, отчёт лендится PR'ом; независимая верификация — остаток (GTD @DO), класс data закрывается по PASS другой сессии.
