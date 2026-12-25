<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Файлы лид-магнитов и полки подписчика лежали на публичном диске и открывались
 * по /storage без входа. Копируем на local и снимаем публичный оригинал.
 */
return new class extends Migration
{
    public function up(): void
    {
        $public = Storage::disk('public');
        $local = Storage::disk('local');

        foreach (['magnets', 'subscriber-magnets'] as $prefix) {
            foreach ($public->allFiles($prefix) as $path) {
                if (! $local->exists($path)) {
                    $stream = $public->readStream($path);
                    if (! is_resource($stream)) {
                        continue;
                    }
                    $local->writeStream($path, $stream);
                    fclose($stream);

                    if ((int) $local->size($path) !== (int) $public->size($path)) {
                        $local->delete($path);

                        continue;
                    }
                }

                if ($local->exists($path) && (int) $local->size($path) === (int) $public->size($path)) {
                    $public->delete($path);
                }
            }
        }
    }

    public function down(): void
    {
        // Обратный перенос снова открыл бы файлы без подписи.
    }
};
