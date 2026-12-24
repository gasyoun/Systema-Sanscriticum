<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Раздатки хинди лежали на публичном диске (lesson_materials/) и открывались
 * по /storage без входа. Копируем на local и снимаем публичный оригинал.
 * Уже лежащие на local файлы не перезаписываем.
 */
return new class extends Migration
{
    public function up(): void
    {
        $public = Storage::disk('public');
        $local = Storage::disk('local');

        foreach ($public->allFiles('lesson_materials') as $path) {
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

    public function down(): void
    {
        // Обратный перенос снова открыл бы файлы без авторизации.
    }
};
