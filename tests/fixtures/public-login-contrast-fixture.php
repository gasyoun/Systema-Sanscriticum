<?php

declare(strict_types=1);

use App\Models\Testimonial;
use Illuminate\Contracts\Console\Kernel;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** Populate only a clean, disposable SQLite database for the dark login fixture. */
$file = config('database.connections.sqlite.database');
$temp = realpath(sys_get_temp_dir());
if (! $app->environment('testing') || config('database.default') !== 'sqlite'
    || ! is_string($file) || ! is_string($temp) || ! is_file($file)
    || ! str_starts_with(realpath($file) ?: '', $temp.DIRECTORY_SEPARATOR)
    || Testimonial::query()->exists()) {
    throw new RuntimeException('Use an empty, migrated temporary SQLite database under APP_ENV=testing.');
}

foreach (range(1, 3) as $number) {
    Testimonial::create([
        'author_name' => "Синтетический автор $number",
        'body' => "Вымышленный текст для теста цветового контраста $number.",
        'is_visible' => true,
        'show_on_login' => true,
    ]);
}
