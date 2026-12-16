# H9034 — дедуп-шторм «Почтальон — аварии» (15-12-2026)

- `H9034_backup_workflow_15.12.26.json` — исходник ДО правки (скоропись rollback; живая копия также на .91: `/root/H9034_backup_workflow_15.12.26.json`).
- `H9034_new_workflow_v6_published.json` — опубликованная версия `e9e4ab7a-ce36-41a3-896f-62b30e479415` (PUT+activate ключом Гасунса).

Суть: дедуп мгновенных TG-алертов (отпечаток workflowId|узел|сообщение, окно 1 ч, Sheets-состояние во вкладке «Дедуп-шторм» Automation_DB), часовая сводка в :20, тестовые полки Manual Trigger. Приёмки и инциденты: gasyoun/Systema-Sanscriticum#4853 (комментарий 7739879792). Executor GLM 5.3, verifier DeepSeek V4.1 Flash (PASS).

Rollback: re-PUT бэкапа + POST /activate тем же ключом.
