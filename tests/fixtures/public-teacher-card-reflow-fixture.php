<?php

declare(strict_types=1);

use App\Models\Teacher;
use Illuminate\Contracts\Console\Kernel;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** This script is for a freshly migrated disposable test database only. */
$file = config('database.connections.sqlite.database');
$temp = realpath(sys_get_temp_dir());
if (! $app->environment('testing') || config('database.default') !== 'sqlite'
    || ! is_string($file) || ! is_string($temp) || ! is_file($file)
    || ! str_starts_with(realpath($file) ?: '', $temp.DIRECTORY_SEPARATOR)
    || Teacher::query()->exists()) {
    throw new RuntimeException('Use an empty, migrated temporary SQLite database under APP_ENV=testing.');
}

Teacher::factory()->create([
    'name' => 'Ирина Лебедева',
    'page_enabled' => true,
    'page_slug' => 'audit-short-name',
    'page_sort' => 1,
]);
Teacher::factory()->create([
    'name' => 'Алексей Пантелеймонович Кондратьев',
    'page_enabled' => true,
    'page_slug' => 'audit-long-name',
    'page_sort' => 2,
    'page_role' => 'Тестовый преподаватель',
    'page_excerpt' => 'Синтетическое описание для проверки ширины карточки.',
]);
