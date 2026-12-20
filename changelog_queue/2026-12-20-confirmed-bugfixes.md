# Подтверждённые баги: дрип мини-курса, дубли заказов, доплата PayPal, касса и вебхук

Закрыты живые дефекты, которые текущие тесты не ловили.

**Доступ.** Дрип «Подготовительной группы» держался только на странице урока. Уроки помечены `is_free`, поэтому записанный студент открывал закрытый урок через ворота записи, завершение, заметку, ДЗ, квиз этапа и API кабинета. `MiniCourseDrip` теперь проверяется в `LessonGate`, `RecordingGateController`, `HomeworkController`, `completeLesson`/`saveNote`, `CabinetController` и `CourseStageQuizController`. Гость без записи дрип по-прежнему не видит.

**Деньги.**
- Вебхук Точки со статусом отказа больше не переводит уже оплаченный заказ в `failed` и не снимает доступ. В журнале решение `rejected_paid_failure`.
- Кассовая выручка финансового штурвала считается по `COALESCE(first_paid_at, created_at)`, а не по дате открытия чекаута.
- Сессия с живым или уже неприменимым промокодом больше не обходит проверку свежего pending на курс.
- Оплата долга видит свежий pending обычного чекаута, не только `is_self_service`.
- Повторная отправка брони, пробного, счёта компании и платного трека марафона переиспользует открытый pending вместо второй строки. Сбой Точки на повторе не помечает уже открытый заказ `failed`.
- Форма PayPal-доплаты закрывает только счёт с признаком доплаты, а не любой pending на 2 000 ₽. Новая заявка без счёта пишется с тарифом `supplement`. Ручное подтверждение такой заявки закрывает её без выдачи доступа к блоку.

**Почта и UI.** `mail:scan-bounces` читает `X-Failed-Recipients` и `Final-Recipient` из сырых заголовков: `imap_headerinfo()` эти поля не отдаёт. У компонентов Alpine убран повторный `x-init="init()"`: Alpine 3 сам вызывает `init()`, второй вызов удваивал heartbeat и слушатели вебинара.

**Тесты.** Регрессии в `MiniCourseDripTest`, `PlainPendingRecheckTest`, `DebtSelfServiceTest`, `DepositTest`, `TrialPurchaseTest`, `CompanyInvoiceTest`, `PaypalSupplementClaimTest`, `PaypalSupplementClaimWaveTest`, `TochkaWebhookTest`, `RevenueScheduleTest`, `ScanBouncesTest`, `MarathonPaidCheckoutTest`. `DeployGuardsApplyTest` пропускает фикстуру row 9, если локальный bash не умеет `declare -A`.
