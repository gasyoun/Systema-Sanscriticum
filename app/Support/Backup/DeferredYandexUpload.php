<?php

declare(strict_types=1);

namespace App\Support\Backup;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/** Durable handoff outside Spatie's temp directory, cache and shallow freshness listing. */
final class DeferredYandexUpload
{
    public const SOURCE = 'backup.copying_zip';

    private const SUFFIX = '.pending';

    // A successful PUT can be invisible for more than one hourly listing.
    private const RETRY_AFTER_SECONDS = 7200;

    private function __construct(private readonly array $identity) {}

    private static function directory(Filesystem $local, string $dir): string
    {
        $state = $dir.'/.webdav';
        if (is_link($local->path($state)) || (! is_dir($local->path($state)) && ! $local->makeDirectory($state))) {
            throw new RuntimeException('Каталог заявок недоступен');
        }

        return $state;
    }

    private static function statePath(string $zip): string
    {
        return dirname($zip).'/.webdav/'.basename($zip);
    }

    /** @return resource Close to release, including on early return. */
    public static function lock(Filesystem $local, string $dir)
    {
        $path = $local->path(self::directory($local, $dir).'/resume.lock');
        $lock = is_link($path) ? false : fopen($path, 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Не удалось получить блокировку докатки');
        }

        return $lock;
    }

    public static function record(string $dir, string $target, int $partBytes): void
    {
        $source = Context::getHidden(self::SOURCE);
        if (! is_string($source) || $dir === '' || $dir !== config('backup.backup.name')
            || ! self::archiveName(basename($source))) {
            throw new RuntimeException('Не удалось определить завершенный локальный ZIP');
        }

        $local = Storage::disk('local');
        $path = $local->path($dir.'/'.basename($source));
        $archive = self::inspect($path);
        if ($archive === null || filesize($source) !== $archive->size()) {
            throw new RuntimeException('Требуется полная локальная копия ZIP с шифрованием AES-256');
        }

        $receipt = $archive->receipt($path, $target, $partBytes);
        $marker = $local->path(self::directory($local, $dir).'/'.basename($source).self::SUFFIX);
        if (is_link($marker)) {
            throw new RuntimeException('Недопустимый путь заявки');
        }
        File::replace($marker, $receipt, 0600);
        if (file_get_contents($marker) !== $receipt) {
            throw new RuntimeException('Заявка на выгрузку не сохранена');
        }
        Log::info('split-upload: локальный ZIP передан на часовую докатку', ['archive' => basename($path)]);
    }

    /** @return array<string, self|null> Keep invalid requests in the map to block partial-group fallback. */
    public static function pending(Filesystem $local, string $dir, string $target, int $partBytes): array
    {
        $pending = [];
        foreach ($local->files(self::directory($local, $dir)) as $marker) {
            if (! str_ends_with($marker, self::SUFFIX)) {
                continue;
            }
            $zip = basename($marker, self::SUFFIX);
            if (! self::archiveName($zip)) {
                continue;
            }
            $path = $local->path($dir.'/'.$zip);
            $archive = self::inspect($path);
            $pending[basename($zip, '.zip')] = $archive && $local->get($marker) === $archive->receipt($path, $target, $partBytes)
                ? $archive : null;
        }

        return $pending;
    }

    /** @return array<int, int> Index => earliest retry. This hint never proves completeness. */
    public static function waiting(Filesystem $local, string $zip): array
    {
        $hint = self::statePath($zip).'.sent';
        if (is_link($local->path($hint)) || ! $local->exists($hint)) {
            return [];
        }
        $times = json_decode((string) $local->get($hint), true);

        return is_array($times) ? array_filter($times, static fn ($until) => is_int($until) && $until > now()->timestamp) : [];
    }

    /** @param  array<int, int>  $waiting */
    public static function sent(Filesystem $local, string $zip, array &$waiting, int $index): void
    {
        $waiting[$index] = now()->timestamp + self::RETRY_AFTER_SECONDS;
        $hint = self::statePath($zip).'.sent';
        if (is_link($local->path($hint)) || ! $local->put($hint, json_encode($waiting, JSON_THROW_ON_ERROR))) {
            Log::warning('split-upload: не удалось сохранить время отправки части');
        }
    }

    public function confirm(Filesystem $local, string $zip, string $target, int $partBytes): void
    {
        $marker = self::statePath($zip).self::SUFFIX;
        if ($local->get($marker) !== $this->receipt($zip, $target, $partBytes) || ! $local->delete($marker)) {
            throw new RuntimeException('Не удалось закрыть заявку на выгрузку');
        }
        $local->delete(self::statePath($zip).'.sent');
        Log::info('split-upload: полный набор подтвержден листингом', ['archive' => basename($zip)]);
    }

    private static function archiveName(string $name): bool
    {
        return preg_match('/^\d{4}(?:-\d{2}){5}\.zip$/D', $name) === 1
            && SplitGroupMath::timestampFromBasename($name) !== null;
    }

    private function receipt(string $path, string $target, int $partBytes): string
    {
        return json_encode([basename($path), $target, $partBytes, $this->identity], JSON_THROW_ON_ERROR);
    }

    public function size(): int
    {
        return $this->identity['size'];
    }

    /** @param  resource  $stream */
    public function matches($stream): bool
    {
        $stat = fstat($stream);

        return $stat !== false && self::identity($stat) === $this->identity;
    }

    private static function identity(array $stat): array
    {
        return array_intersect_key($stat, array_flip(['dev', 'ino', 'size', 'mtime', 'ctime']));
    }

    public static function inspect(string $path): ?self
    {
        clearstatcache(true, $path);
        if (is_link($path) || ! is_file($path)) {
            return null;
        }
        $identity = self::identity(stat($path));
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            $files = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                if ($entry === false) {
                    return null;
                }
                // LiveTreeZip leaves empty directory entries unencrypted.
                if ($entry['size'] === 0 && str_ends_with($entry['name'], '/')) {
                    continue;
                }
                if (($entry['encryption_method'] ?? null) !== ZipArchive::EM_AES_256) {
                    return null;
                }
                $files++;
            }
            clearstatcache(true, $path);
            if ($files === 0 || is_link($path) || ! is_file($path) || self::identity(stat($path)) !== $identity) {
                return null;
            }

            return new self($identity);
        } finally {
            $zip->close();
        }
    }
}
