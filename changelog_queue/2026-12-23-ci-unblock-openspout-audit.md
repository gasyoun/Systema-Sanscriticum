# Временный audit-ignore OpenSpout, чтобы пропустить required-CI к гейту Бюлера

**28.12.2026 — исключение снято.** В [обновлённой рекомендации](https://github.com/openspout/openspout/security/advisories/GHSA-84qc-g7hh-cwgg)
указан патч и для ветки 4.x. Обновили OpenSpout с 4.32.0 до 4.33.1 без смены
PHP 8.3 и Filament 3. `composer audit --locked` проходит без исключений.

## Исходное решение от 23.12.2026

23.12.2026 `composer audit --locked` стал красным на новой advisory
`PKSA-fzw3-cjhk-3239` / GHSA-84qc-g7hh-cwgg (openspout/openspout, high, DoS на
чтении ODS/XLSX). Исправлена только ветка 5.16.1+, она требует PHP 8.4; проект
на PHP 8.3 и Filament 3.3.62 требует `openspout/openspout ^4.23`. В 4.x фикса
не будет (так в advisory). Это блокирует ВСЕ PR в main, не только наш.

Чтобы current PR мог пройти required checks:
- npm-обновление es-toolkit 1.54.0 + postcss-selector-parser 7.2.1 взято из
  открытого PR #5764 (тот же фикс, отдельным коммитом);
- в `composer.json` → `config.audit.ignore` добавлен ровно один ID
  `PKSA-fzw3-cjhk-3239`; остальные advisory по-прежнему валят аудит.

В приложении нет ни одного читателя OpenSpout / Filament ImportAction — только
экспортёры (`app/Filament/Exports/*`), т.е. writer, а не уязвимый reader; это
снижает достижимость, но не отменяет долг. Follow-up: PHP 8.4 + Filament 4
(или иной путь к openspout 5.x) и снять ignore. Audit-ignore — временный, не
новая политика.
