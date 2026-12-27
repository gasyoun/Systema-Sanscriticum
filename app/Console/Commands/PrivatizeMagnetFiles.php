<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Лид-магниты лендингов и файлы полки подписчика лежали на публичном диске
 * и открывались по /storage без входа. Команда переносит их на local.
 * По умолчанию dry-run; запись только с --apply.
 */
class PrivatizeMagnetFiles extends Command
{
    protected $signature = 'magnets:privatize-files {--apply : перенести файлы и удалить публичные оригиналы}';

    protected $description = 'Переносит magnets/ и subscriber-magnets/ с публичного диска на приватный';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $public = Storage::disk('public');
        $local = Storage::disk('local');
        $copied = 0;
        $removed = 0;

        foreach (['magnets', 'subscriber-magnets'] as $prefix) {
            foreach ($public->allFiles($prefix) as $path) {
                if (! $local->exists($path)) {
                    if ($apply) {
                        $stream = $public->readStream($path);
                        if (! is_resource($stream)) {
                            $this->error("cannot read {$path}");

                            continue;
                        }
                        $local->writeStream($path, $stream);
                        fclose($stream);

                        if ((int) $local->size($path) !== (int) $public->size($path)) {
                            $local->delete($path);
                            $this->error("size mismatch, rolled back {$path}");

                            continue;
                        }
                    }
                    $copied++;
                }

                if ($apply && $local->exists($path) && (int) $local->size($path) === (int) $public->size($path)) {
                    $public->delete($path);
                    $removed++;
                }
            }
        }

        $this->info(($apply ? 'APPLY' : 'DRY-RUN')." copied={$copied} removed-public={$removed}");

        return self::SUCCESS;
    }
}
