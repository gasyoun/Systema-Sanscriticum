<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Backup\SplitGroupMath;
use App\Support\ServerGuards\GuardSpec;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use Throwable;
use ZipArchive;

final class BackupCapacity extends Command
{
    protected $signature = 'backup:capacity';

    protected $description = 'Оценить пик занятого места по последнему локальному ZIP без запуска копирования';

    public function handle(): int
    {
        $check = 'пороги мониторинга';
        try {
            $spec = GuardSpec::fromFile(config('server_guards.spec_path'));
            $limit = filter_var($spec->get('TAMPER_DISK_MAX_PCT'), FILTER_VALIDATE_INT);
            $days = filter_var($spec->get('BACKUP_MAX_AGE_DAYS'), FILTER_VALIDATE_INT);
            $minimum = filter_var($spec->get('BACKUP_MIN_ARCHIVE_MB'), FILTER_VALIDATE_INT);
            if ($limit < 1 || $limit > 100 || $days < 1 || $minimum === false || $minimum < 0) {
                return $this->unknown($check);
            }

            $check = 'локальный каталог копий и временный каталог';
            $name = config('backup.backup.name');
            $root = config('filesystems.disks.local.root');
            $stage = config('backup.backup.temporary_directory');
            if (config('filesystems.disks.local.driver') !== 'local' || ! $root || ! $name || in_array($name, ['.', '..'], true)
                || strpbrk($name, '/\\') !== false || ! is_dir($stage) || is_link($stage)) {
                return $this->unknown($check);
            }
            $dir = rtrim($root, '/\\').DIRECTORY_SEPARATOR.$name;
            if (! is_dir($dir) || is_link($dir)) {
                return $this->unknown($check);
            }

            $check = 'единый корневой том и доступность GNU stat';
            $volume = $this->volume($stage, $dir);
            if ($volume === null) {
                return $this->unknown($check);
            }
            [$block, $used, $available] = $volume;

            $check = 'свежий локальный ZIP с файлами и SQL-дампом';
            $peak = $this->peak($dir, $stage, $block, $days, $minimum);
            if ($peak === null) {
                return $this->unknown($check);
            }
        } catch (Throwable) {
            // Filesystem and ZIP exceptions may contain private paths.
            return $this->unknown($check);
        }

        $remaining = $available - $peak;
        $this->line('Оценка при прежнем объеме данных, без учета роста и параллельных записей.');
        $this->line('Свободно сейчас: '.$this->size($available));
        $this->line('Дополнительно на пике: '.$this->size($peak));
        if ($remaining < 0) {
            $this->error('NO_SPACE: не хватит '.$this->size(-$remaining));

            return self::FAILURE;
        }

        $this->line('Остаток на пике: '.$this->size($remaining));
        // GNU df excludes reserved blocks and rounds the percentage up.
        $total = $used + $available;
        $percent = intdiv(100 * ($used + $peak) + $total - 1, $total);
        $gap = $used + $peak - intdiv($limit * $total, 100);
        $floor = (int) config('storage_watch.min_free_disk_mb') * 1024 ** 2;
        if ($gap > 0) {
            $this->warn("OVER_LIMIT: пик {$percent}%, порог {$limit}%. На том же диске до порога не хватает ".$this->size($gap));
        }
        if ($remaining < $floor) {
            $this->warn('LOW_RESERVE: остаток ниже минимума '.$this->size($floor));
        }
        if ($gap > 0 || $remaining < $floor) {
            return self::FAILURE;
        }

        $this->info("WITHIN_LIMIT: пик {$percent}%, порог {$limit}%.");

        return self::SUCCESS;
    }

    private function unknown(string $check): int
    {
        $this->error('UNKNOWN: проверьте '.$check.'.');

        return self::INVALID;
    }

    /** @return array{int, int, int}|null */
    private function volume(string $stage, string $dir): ?array
    {
        $result = Process::timeout(5)->run(['stat', '-f', '-c', '%i %S %b %f %a', '--', '/', $stage, $dir]);
        $rows = explode("\n", trim($result->output()));
        if (! $result->successful() || count($rows) !== 3) {
            return null;
        }
        // Compare filesystem IDs, not free block counts: other writers can be active.
        $id = explode(' ', $rows[0])[0];
        foreach ($rows as $row) {
            if (! preg_match('/^([a-f0-9]+) (\d+) (\d+) (\d+) (\d+)$/D', $row, $match)
                || trim($match[1], '0') === '' || $match[1] !== $id) {
                return null;
            }
        }
        [, $block, $total, $free, $available] = array_map('intval', explode(' ', $rows[0]));
        if ($block < 1 || $free > $total || $available > $free || ($free === $total && $available === 0)
            || $total * $block > intdiv(PHP_INT_MAX, 101)) {
            return null;
        }

        return [$block, ($total - $free) * $block, $available * $block];
    }

    private function peak(string $dir, string $stage, int $block, int $days, int $minimum): ?int
    {
        // Do not skip a broken newest ZIP and silently use an older, smaller one.
        $latest = null;
        foreach (scandir($dir, SCANDIR_SORT_DESCENDING) as $file) {
            if (! preg_match('/^\d{4}(?:-\d{2}){5}\.zip$/D', $file)) {
                continue;
            }
            $latest = SplitGroupMath::timestampFromBasename($file);
            if ($latest !== null) {
                break;
            }
        }
        $now = now()->timestamp;
        if ($latest === null || $latest > $now || $now - $latest >= $days * 86400) {
            return null;
        }
        $path = $dir.'/'.$file;
        clearstatcache(true, $path);
        if (is_link($path) || ! is_file($path) || ! is_readable($path) || filesize($path) < $minimum * 1024 ** 2) {
            return null;
        }
        $before = stat($path);
        $allocated = static fn (int $bytes): int => intdiv($bytes + $block - 1, $block) * $block;
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }
        $snapshots = $dump = $manifest = 0;
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                if ($entry === false || $entry['size'] < 0) {
                    return null;
                }
                $name = $entry['name'];
                $sql = preg_match('~^db-dumps/mysql-[^/]+\.sql$~D', $name);
                // Manifest stores absolute paths with LF, including directories.
                $manifest += strlen($sql ? $stage.'/temp/' : '/') + strlen(rtrim($name, '/')) + 1;
                $snapshots += $allocated($entry['size']);
                if ($sql) {
                    $dump += $allocated($entry['size']);
                }
            }
        } finally {
            $zip->close();
        }

        clearstatcache(true, $path);
        $identity = array_intersect_key($before, array_flip(['dev', 'ino', 'size', 'mtime', 'ctime']));
        if ($dump === 0 || $snapshots <= $dump || is_link($path) || ! is_file($path)
            || array_diff_assoc($identity, stat($path))) {
            return null;
        }

        // Budget one php://temp chunk even if the temporary stream spills to a different volume.
        $split = config('backup.backup.split_upload');
        $chunk = 0;
        if (! $split['defer_upload'] && ! in_array($split['disk'], ['', 'local'], true) && $split['max_part_mb'] > 0) {
            $chunk = $allocated(min($before['size'], $split['max_part_mb'] * 1024 ** 2));
        }

        // LiveTreeZip releases its snapshots before Spatie copies the staged ZIP to local.
        $archive = $allocated($before['size']);

        return $dump + $allocated($manifest) + $archive + max($snapshots, $archive + $chunk);
    }

    private function size(int $bytes): string
    {
        return sprintf('%.2f ГиБ (%d байт)', $bytes / 1024 ** 3, $bytes);
    }
}
