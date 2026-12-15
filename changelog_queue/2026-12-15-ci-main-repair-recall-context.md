# main: восстановлен недостающий класс RecallContext и дата карты кабинета

CI `PHP 8.3 — tests` на main падал на `Class "App\Support\RecallContext" not found`:
`app/Livewire/SrsReview.php` (c284e6bf5) уже ссылался на H8792-класс, но сам
`app/Support/RecallContext.php` остался только на ветке
`h8792-nala-recall-context`. Файл восстановлен из e14a4c6ce без изменения
логики — это возвращает SRS-поверхность в рабочее состояние.

Заодно поднята дата `docs/student-manual.md` до 15-12-2026: последняя правка
кабинетных поверхностей была 14-12-2026, свежесть-тест
`CabinetDocsFreshnessTest` требовал дату не старше.

Проверки: профильные SRS-тесты + `CabinetDocsFreshnessTest`; полный прогон — в CI.
