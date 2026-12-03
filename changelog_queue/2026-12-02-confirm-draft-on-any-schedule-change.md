# Черновик на подтверждение после правки расписания из админки

Раньше обновлённый черновик уходил преподавателю в личку только с суточным свипом (`courses:post-schedule --due`), а правка расписания из админки (перенос, удаление, перегенерация) до подтверждения ждала до 24 часов. Теперь любое изменение расписания любой дорожкой сразу ставит в очередь обновлённый черновик.

Механизм: новый джоб `NotifyScheduleConfirmDraft` (дедуп по группе на 90 с через `ShouldBeUnique`) → `ScheduleConfirmService::draft(force: false)` (сверка с хешем последней отправленной версии отсекает неизменённое). Источники: `ScheduleObserver` на created/updated(содержательные поля: start/end/title/description/is_overview/group_id)/deleted/restored — покрывает админку, консоль, прямые правки; `ScheduleMover::cancelAndShiftWeek` шлёт джоб явно, потому что каскад идёт через `saveQuietly` и обсервер его не видит. Telegram-команда «Отмена/Снять» больше не шлёт черновик отдельно — покрыта тем же контуром. Перегенерация потока уже была покрыта (`sendForGroup` → draft).

Проверки: `ScheduleConfirmTest` 16/16 (добавлены «правка из админки уходит в джоб», «служебные метки не дёргают черновик», «Telegram-сдвиг уходит в джоб»), `ScheduleMoverTest`/`DateAwareCancelCommandTest`/`ZapisiCancelUsageHintTest`/`AnnounceCancelTest` зелёные, Pint чист.
