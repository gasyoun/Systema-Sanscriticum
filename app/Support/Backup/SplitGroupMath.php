<?php

declare(strict_types=1);

namespace App\Support\Backup;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Чистая математика групп частей split-upload: разбор имён
 * `<stem>.part-NN-of-NN.zip`, полнота группы, новейшая ПОЛНАЯ запись.
 *
 * Живёт отдельно от SplitUploadToYandex, чтобы свежестный аудит
 * (ShellSystemInspector) и сам слушатель считали одинаково и никто из них
 * не тянул файловую логику другого.
 */
final class SplitGroupMath
{
    public const PART_PATTERN = '/^(?<stem>\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2})\.part-(?<index>\d+)-of-(?<total>\d+)\.zip$/';

    /**
     * Зона, в которой записаны имена архивов (Y71).
     *
     * spatie/laravel-backup снимает бэкап в 02:00 МСК, поэтому `HH-MM-SS` в
     * имени — настенные часы Москвы, а не ambient-зона процесса. Пока разбор
     * шёл через `strtotime()`, результат зависел от `date_default_timezone`
     * (в проде её выставлял bootstrap, а в тестах — порядок прогона), и один
     * и тот же файл получал три разных timestamp'а. Держим зону константой,
     * а не `config('app.timezone')`: разбор имён — чистая функция, ей нельзя
     * зависеть от загруженного приложения. Значение обязано совпадать с
     * `config/app.php → timezone`.
     */
    public const ARCHIVE_TIMEZONE = 'Europe/Moscow';

    /**
     * Дата архива из имени файла — `YYYY-MM-DD-HH-MM-SS.zip` или
     * `YYYY-MM-DD-HH-MM-SS.part-N-of-M.zip`. Именно из ИМЕНИ, а не из mtime:
     * mtime на WebDAV — время загрузки в облако, и свежесть поехала бы
     * (spatie `Backup::date()` парсил имя же — 0bn, 16-09-2026).
     *
     * Имя читается как настенные часы {@see self::ARCHIVE_TIMEZONE} — так же,
     * как их пишет spatie. Ambient `date_default_timezone` на результат не
     * влияет (Y71: раньше влияла, и 3 теста падали на 10800 с ровно из-за
     * UTC-окружения). Невозможная дата/время в имени (`2026-13-01`, `25:00:00`)
     * — мусор, а не повод к переносу: отдаём null.
     */
    public static function timestampFromBasename(string $basename): ?int
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})-(\d{2})-(\d{2})-(\d{2})/', basename($basename), $m) !== 1) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            sprintf('%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4]),
            new DateTimeZone(self::ARCHIVE_TIMEZONE),
        );

        if ($parsed === false) {
            return null;
        }

        // До PHP 8.2 getLastErrors() отдаёт массив с нулями вместо false —
        // поэтому проверяем и форму, и счётчики.
        $errors = DateTimeImmutable::getLastErrors();

        if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return $parsed->getTimestamp();
    }

    /**
     * Сгруппировать имена файлов-частей по стволу.
     *
     * @param  list<string>  $basenames
     * @return array<string, array{total: int, indices: array<int, bool>}>
     */
    public static function parseGroups(array $basenames): array
    {
        $groups = [];

        foreach ($basenames as $name) {
            if (preg_match(self::PART_PATTERN, $name, $m) !== 1) {
                continue;
            }

            $index = (int) $m['index'];
            $total = (int) $m['total'];
            $groups[$m['stem']] ??= ['total' => $total, 'indices' => []];

            // Разнобой total внутри одного ствола — мусор/повреждение,
            // такая группа никогда не считается полной.
            if ($groups[$m['stem']]['total'] !== $total) {
                $groups[$m['stem']]['total'] = -1;
            }

            $groups[$m['stem']]['indices'][$index] = true;
        }

        return $groups;
    }

    /**
     * @param  array{total: int, indices: array<int, bool>}  $group
     */
    public static function isComplete(array $group): bool
    {
        if ($group['total'] < 1) {
            return false;
        }

        for ($i = 1; $i <= $group['total']; $i++) {
            if (! isset($group['indices'][$i])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Новейшая ПОЛНАЯ запись из списка файлов диска.
     *
     * Одиночный zip без .part- — полная запись сам по себе; группа частей
     * полна только когда все индексы 1..total на месте. Одиночная часть
     * (в том числе ровно max_part_mb байт — класс, проходящий порог
     * BACKUP_MIN_ARCHIVE_MB) полным архивом НЕ считается: H3371 показал,
     * что оборванная группа оставляет такие части на диске неделями.
     *
     * @param  list<array{name: string, timestamp: int, bytes: int}>  $entries
     * @return array{timestamp: int, bytes: int}|null
     */
    public static function newestCompleteEntry(array $entries): ?array
    {
        $best = null;
        $groups = [];

        foreach ($entries as $entry) {
            $base = basename($entry['name']);

            if (preg_match(self::PART_PATTERN, $base, $m) !== 1) {
                if (! str_ends_with($base, '.zip') || str_contains($base, '.part-')) {
                    continue;
                }

                if ($best === null || $entry['timestamp'] > $best['timestamp']) {
                    $best = ['timestamp' => $entry['timestamp'], 'bytes' => $entry['bytes']];
                }

                continue;
            }

            $stem = $m['stem'];
            $groups[$stem] ??= ['total' => null, 'indices' => [], 'timestamp' => 0, 'bytes' => 0];

            if ($groups[$stem]['total'] !== null && $groups[$stem]['total'] !== (int) $m['total']) {
                $groups[$stem]['total'] = -1;
            } elseif ($groups[$stem]['total'] === null) {
                $groups[$stem]['total'] = (int) $m['total'];
            }

            $groups[$stem]['indices'][(int) $m['index']] = true;
            $groups[$stem]['timestamp'] = max($groups[$stem]['timestamp'], $entry['timestamp']);
            $groups[$stem]['bytes'] += $entry['bytes'];
        }

        foreach ($groups as $group) {
            if (! self::isComplete(['total' => $group['total'], 'indices' => $group['indices']])) {
                continue;
            }

            if ($best === null || $group['timestamp'] > $best['timestamp']) {
                $best = ['timestamp' => $group['timestamp'], 'bytes' => $group['bytes']];
            }
        }

        return $best;
    }
}
