# Пост расписания в чатах групп: 2 раза за курс — старт и финиш, корректировка — следующие 4

_Created: 14-12-2026 · Last updated: 14-12-2026_

Рулинг MG 14-12-2026: «нужно постить расписание в чат только 2 раза, в начале
курса и ближе к завершению. сейчас каждую неделю. и дополнительный пост если
произошли корректировки расписания.»

Повод: H8890 (полное раз в год, изменение — следующие 4) всё равно давал
короткие посты при каждой правке, а расписание меняется почти каждую неделю.

## Правило

| Событие | Что уходит в чат группы |
|---|---|
| Веха старта: первое занятие в пределах 7 дней **или** уже прошло 1–4 занятия, стартового полного ещё не было | полный пост (обзорное + занятия 1–N), **один раз** на группу |
| Веха финиша: курс уже начался и осталось 1–4 нумерованных занятия, финишного полного ещё не было | полный пост, **один раз** на группу |
| Расписание изменилось с прошлой отправки (`schedule_hash`), вехи не наступили | дополнительный короткий пост — **следующие 4 занятия** (`MODE_NEXT4`) |
| До старта курса, ни одной отправки ещё не было и веха не наступила | ничего: расписание ждёт стартового окна (генерация заранее в чат не постит) |
| Закончившаяся группа (нет будущих занятий) | **ничего не пишем** — H8903 |
| Ручной вызов `courses:post-schedule {courseId}` | полный пост — явное действие человека |

Счётчик — на группу (поток), не на курс: у курса с двумя группами у каждой
свой чат и свои две вехи. Годовой счётчик H8890 (`full_sent_at`, 365 дней)
отменён; колонка `full_sent_at` оставлена в БД только для отката миграции,
новый код её не читает.

Свип `courses:post-schedule --due` проверяет не только изменившиеся за 24 ч
расписания, но и группы с наступившей вехой — иначе старт курса не сработал бы
у группы, чьё расписание сгенерировано заранее и с тех пор не менялось.

## Где живёт

- [FullSchedulePost](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Services/Schedule/FullSchedulePost.php) — `remainingLessonCount()`, `firstSessionStart()`, `hasStarted()` для вех; `telegramHtml(?int $futureLimit)` и `NEXT_LESSONS` не изменились.
- [SchedulePostSender](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Services/Schedule/SchedulePostSender.php) — `MILESTONE_START` / `MILESTONE_END`, `dueMilestones()`, `modeForGroup()` (полный только на вехе, иначе следующие 4), `dueGroups()` / `milestoneDueGroups()`; `schedule_hash` отличает реальную корректировку от повторного захода.
- [PostCourseSchedule](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Console/Commands/PostCourseSchedule.php) — ручной вызов курса полный, `--due`-свип ходит по `dueGroups()`.
- [ScheduleConfirmService](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Services/Telegram/ScheduleConfirmService.php) — черновик и публикация тем же `modeForGroup()`.
- Миграция [`2026_12_14_000000_add_milestones_to_schedule_posts_table.php`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/database/migrations/2026_12_14_000000_add_milestones_to_schedule_posts_table.php) — `schedule_hash`, `start_sent_at`, `end_sent_at`; бэкфилл существующих строк: `start_sent_at = full_sent_at`, `schedule_hash = text_hash`, чтобы в день выката не было повторного полного поста.

## Что НЕ меняется

- Витрины: `/raspisanie`, виджет, страница курса — расписание там живёт целиком.
- `text()` (превью в админке и `--dry`) — полный текст.
- Ответы в личке студенту (`student-schedule-help`) — адресный ответ, не пост в группу.
- Закончившийся поток без будущих занятий не получает ничего (H8903), чат кормит живой поток.

## Проверки

```bash
php -d memory_limit=-1 vendor/bin/phpunit --filter \
  'FullSchedulePostTest|SchedulePostSenderTest|PostCourseScheduleCommandTest|ScheduleConfirmTest'
```

14-12-2026: зелёные (FullSchedulePostTest + SchedulePostSenderTest +
PostCourseScheduleCommandTest — 36 тестов / 180 assertions; смежные
ScheduleConfirmTest, ScheduleMoverTest, DateAwareCancelCommandTest,
AnnounceCancelTest, PublicSchedulePageTest — 56 тестов / 238 assertions).
Pint чист.

_к.ф.н. М.Ю. Гасунс_
