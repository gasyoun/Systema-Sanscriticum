# Материалы Кочергиной — проверенные preview-маршруты (H8210)

_Created: 27-12-2026 · Last updated: 27-12-2026_

_к.ф.н. М.Ю. Гасунс_

Реестр проверенных маршрутов открытых страниц материалов и наборов (H8210).
**Это preview-проверки, НЕ production-ссылки**: production deploy — отдельное
человеческое действие по правилам repo. Проверено локально:
`artisan serve` (php@8.3) на свежем sqlite + миграции, дата 2026-12-27.

## Маршруты (все — без auth, гость получает 200 напрямую)

| Маршрут | Код | Что на странице |
|---|---|---|
| `/materialy` | 200 | Все 5 наборов с условиями выдачи |
| `/materialy/start` | 200 | Старт: алфавит и первая домашка |
| `/materialy/ligatury` | 200 | Чтение сочетаний: лигатуры |
| `/materialy/makshika` | 200 | Первая шлока «Макшика» (точный текст) |
| `/materialy/slovari` | 200 | Словари и электронная работа |
| `/materialy/tablicy` | 200 | Грамматические таблицы (заблокировано) |
| `/materialy/zalizniak` | 200 | Конспект Зализняка: веб-версия + оглавление |
| `/materialy/zalizniak/mdx` | 200 | MDX скачиванием (octet-stream) |
| `/materialy/<мусор>` | 404 | Неизвестный набор |

Обход и MIME (реальные команды, локальный сервер `127.0.0.1:8128`):

```bash
for u in /materialy /materialy/start /materialy/ligatury /materialy/makshika \
         /materialy/slovari /materialy/tablicy /materialy/zalizniak \
         /materialy/net-takogo-nabora; do
  curl -s -o /dev/null -w "%{http_code} %{redirect_url} $u\n" "http://127.0.0.1:8128$u"
done
# 200  /materialy … 200 /materialy/zalizniak; 404  /materialy/net-takogo-nabora
# redirect_url пуст на всех 200 — auth-редиректа нет.
```

## Загрузки (MIME)

| Файл | URL | Content-Type |
|---|---|---|
| PDF (22 стр., проверен) | `/materialy-assets/zalizniak/konspekt-2015-11.pdf` | `application/pdf` |
| DOCX (исходник) | `/materialy-assets/zalizniak/konspekt-2015-11.docx` | `application/vnd.openxmlformats-officedocument.wordprocessingml.document` |
| Шрифт (OFL) | `/materialy-assets/zalizniak/LinLibertine_R_G.ttf` | `font/ttf` |

MDX (MDict) в набор не включён: 109 КБ — ×5.5 превышение лимита
token-size-gate репозитория, резать бинарный контейнер нельзя. Канон живёт в
SanskritGrammar/ZalizniakKonspekt_2004; раздача MDict-формата — остаточная
строка @DO (варианты: release-asset / внешний хост / решение MG).

## Что внутри страниц (выборка)

- `makshika`: деванагари `मक्षिका` присутствует (grep = 1); слова, порядок
  работы, перевод (рабочий, v1).
- `zalizniak`: 43 якоря реестра ANCHORS.tsv — и в оглавлении, и в тексте
  (`id="za-…"`, grep `za-sandhi-vneshnie` = 2: ссылка + инъекция).
- `start`: заблокированные пункты отдаются «Ожидает источник…» без ссылок
  (grep = 1).
- Viewport meta на страницах = 1 (мобильный рендер layout.articles,
  Tailwind-грид); проверки на реальном устройстве НЕ проводились —
  ограничение записано в Risks хэндоффа.

## Автопроверки

`artisan test --filter=MaterialyOpenPagesTest` → **9 passed (167 assertions)**,
включая parity-гейт билдера `scripts/build_materialy_zalizniak.py --check`
(derive-don't-store: веб-фрагмент и TOC пересобираются из DOCX + ANCHORS.tsv
байт-в-байт). Pint: passed.

## Замечания

- В платформе уже есть `/online/materialy` (платные материалы магазина,
  `shop.materials`) — имя совпадает, URL не конфликтует; путаницы избегать:
  открытые наборы — `/materialy`, магазин — `/online/materialy`.
- Каталог статики называется `public/materialy-assets/`, потому что каталог
  `public/materialy/` затеняет маршрут `/materialy` (статика перехватывает
  запрос до index.php — поймано на preview-сервере; в nginx с try_files
  было бы то же самое).
- Version-пометка консспекта честная: цифровое издание 2015-11-X
  (SanskritGrammar/ZalizniakKonspekt_2004); тождество историческому файлу
  «Лихушина 17.12.15» из папки handouts НЕ сверено (исходник недоступен);
  объём 22 страницы и содержание соответствуют его описанию.

_Dr. Mārcis Gasūns_
