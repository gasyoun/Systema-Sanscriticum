# H6306 Runbook: отказ незашифрованного off-site архива + установка секрета

_Дата: 11-10-2026 · Repo: Systema-Sanscriticum · Источник разрыва: [reports/MATURITY_BACKUPS_DR_2026-10-09.md](../../reports/MATURITY_BACKUPS_DR_2026-10-09.md) канал 3_

## Что изменилось (код)

| Поверхность | Поведение |
|---|---|
| `App\Support\Backup\OffsiteArchiveEncryptionGate` | Единая точка правды: offsite включён? пароль задан? (`trim !== ''`, пустая строка = отсутствие). Значение пароля наружу не отдаётся — только факты и env-ключ в тексте причины. |
| `SplitUploadToYandex::handle()` | Префлайт ДО первой части: нет пароля → `Log::error` с причиной + `return`. Ни одна часть не уезжает. Local-копия не страдает. |
| `SplitUploadToYandex::resumeOffsite()` | Тот же отказ для докатки (`backup:resume-yandex-parts`): незавершённая группа НЕ добивается без пароля. |
| `DeployConfigPreflight` (deploy:config-preflight) | В проде при включённой off-site ноге без пароля — **hard-fail деплоя** (наравне с SESSION_SECURE_COOKIE, H3311). Rollback-деплой не блокирует (вызывается только в forward-деплое). |

Не тронуто: local-копия spatie (пишется как раньше), restic-нога (systemd-таймеры
на .92, отдельный контур), исторические части на Диске (не удаляются, не
перезаливаются), расписание backup:run (его ремонт — H6124).

## Синтетические проверки (все зелёные, см. PR)

`tests/Feature/Backup/OffsiteArchiveEncryptionGateTest.php` (8 тестов, 21
assertion): отказ без пароля / с пустым паролем / отказ докатки / прохождение
с паролем / preflight 3 исхода / round-trip AES-256 (нечитаем без пароля,
байт-в-байт с паролем, hash match).

## Установка секрета в прод — ОТДЕЛЬНАЯ gated-op (по слову MG)

1. Сгенерировать: `openssl rand -base64 32`; положить в менеджер паролей MG.
2. `BACKUP_ARCHIVE_PASSWORD=<значение>` в `/var/www/html/.env` (.92, root).
   Шаблон с инструкцией: `ops/backup/archive-encryption.env.example`
   (реальный `ops/backup/archive-encryption.env` — gitignored).
3. `cd /var/www/html && php artisan config:cache`.
4. Факт-проверка (без чтения значения):
   `grep -c "^BACKUP_ARCHIVE_PASSWORD=." .env` → `1`.
5. До установки секрета forward-деплой прода стоит на
   `deploy:config-preflight` (hard-fail) — это задуманный гейт,
   заставляющий поставить секрет; rollback-деплой не блокируется.

## Поведение после установки

- Следующий `backup:run` создаст зашифрованный (AES-256) архив; части на
  Диске поедут только от него.
- Старые открытые группы на Диске доживают до retention-чистки
  (`keep_parts_days`, по умолчанию 16) и удаляются ЦЕЛИКОМ штатно.
  **Не удалять и не перезаливать руками** (контракт H6306).

## Восстановление ZIP из частей (WebDAV, не Restic)

Скачайте части **одного** архива в пустой каталог на машине восстановления.
Не меняйте имена. Не склеивайте файлы по алфавиту: после `part-10` может
идти `part-100`, а не `part-11`. Нужны все номера от 1 до N ровно по одному.

В этом каталоге выполните команду (Bash, Python 3.8+). Она проверит имена и
размеры до сборки, прочитает части по номерам и не перезапишет готовый ZIP.
Понадобится свободное место еще на один архив.

```bash
python3 - <<'PY'
from pathlib import Path
import re
import shutil

files = list(Path('.').glob('*.zip'))
pattern = r'([0-9]{4}(?:-[0-9]{2}){5})\.part-[0-9]+-of-([0-9]+)\.zip'
match = re.fullmatch(pattern, files[0].name) if files else None
if not match or len(files) < 2 or int(match[2]) != len(files):
    raise SystemExit('Нет полного набора частей одного архива')
stem, n = match[1], len(files)
parts = [Path(f'{stem}.part-{i:02d}-of-{n:02d}.zip') for i in range(1, n + 1)]
if set(files) != set(parts) or any(p.is_symlink() or not p.is_file() for p in parts):
    raise SystemExit('Проверьте дату архива, номера частей и тип файлов')
sizes = [p.stat().st_size for p in parts]
if any(s != sizes[0] for s in sizes[:-1]) or not 0 < sizes[-1] <= sizes[0]:
    raise SystemExit('Не совпадают размеры частей')
with Path(f'{stem}.zip').open('xb') as out:
    for part in parts:
        with part.open('rb') as src:
            shutil.copyfileobj(src, out)
    if out.tell() != sum(sizes):
        raise SystemExit('Размер архива не совпал с суммой размеров частей')
print(f'{stem}.zip: {n} частей, {sum(sizes)} байт')
PY
```

Проверьте собранный ZIP командой **«Тестировать» в 7-Zip**. Введите пароль
в окне программы, не в командной строке. Если есть SHA-256 исходного ZIP,
сверьте его с результатом сборки. При любой ошибке не используйте результат:
проверьте исходные части и повторите сборку в новом каталоге. Распаковывайте
только проверенный архив и только в отдельный каталог.

## Откат (rollback)

- Код: revert коммита(ов) PR — поведение возвращается к «льёт без вопросов»
  (этот runbook существует, чтобы этого не делать молча).
- Конфиг (мягче): убрать `BACKUP_ARCHIVE_PASSWORD` из .env + `config:cache` —
  off-site выгрузка встанет с громким `Log::error` (безопасный отказ, не
  потеря), local-копия и restic продолжат. Это штатный способ «выключить
  off-site ногу, не выключая бэкапы».

## Риски / границы

- Если пароль потерян — off-site история после установки НЕ читается:
  пароль хранится в менеджере паролей MG вместе с restic-паролем.
- Пустая строка в env (= шаблон .env.example) ≠ «выключено»: гейт считает
  её отсутствием и запрещает выгрузку. Выключение off-site — только
  `BACKUP_SPLIT_DISK`... точнее `backup.backup.split_upload.disk = local`.
- Guards (backup-fresh по полным группам) честно краснеют, пока пароля
  нет — это сигнал, а не поломка мониторинга.

_Gasūns · H6306_
