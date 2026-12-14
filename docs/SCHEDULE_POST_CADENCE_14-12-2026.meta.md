---
metadoc: SCHEDULE_POST_CADENCE_14-12-2026.md
Created: 14-12-2026
Last updated: 14-12-2026
genre: policy
owner: DeepSeek Harness agent
---

_Created: 14-12-2026 · Last updated: 14-12-2026_

Политика постов расписания в чатах обучения групп (рулинг MG 14-12-2026):
полное расписание — 2 раза за курс (веха старта и веха финиша, по одному разу
на группу); корректировка расписания — дополнительный короткий пост (следующие
4 занятия); до старта курса первый пост ждёт окно старта; ручной прогон курса
остаётся полным. Годовой счётчик H8890 отменён.

Потребители: [app/Services/Schedule/SchedulePostSender.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Services/Schedule/SchedulePostSender.php) (вехи, `schedule_hash`, `start_sent_at`/`end_sent_at`), [app/Services/Schedule/FullSchedulePost.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Services/Schedule/FullSchedulePost.php) (`remainingLessonCount`, `firstSessionStart`, `hasStarted`), [app/Console/Commands/PostCourseSchedule.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Console/Commands/PostCourseSchedule.php) (ручной полный / `--due` по `dueGroups()`), [app/Services/Telegram/ScheduleConfirmService.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Services/Telegram/ScheduleConfirmService.php) (черновик и публикация — тот же вариант). Не меняет витрины (`/raspisanie`, виджет, страница курса) и `text()`.

История ревизий: 13-12-2026 H8890 — раз в год + следующие 4; 13-12-2026 H8897 — годовой полный только идущей группе; 13-12-2026 H8903 — закончившийся поток не получает постов; 14-12-2026 — замена H8890 на две вехи (старт/финиш), корректировка — следующие 4, миграция `2026_12_14_000000_add_milestones_to_schedule_posts_table`.

_к.ф.н. М.Ю. Гасунс_
