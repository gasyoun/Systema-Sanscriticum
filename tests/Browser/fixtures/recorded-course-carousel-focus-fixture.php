<?php

declare(strict_types=1);

use App\Models\Course;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;

$root = dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';

if (getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== ':memory:') {
    throw new RuntimeException('Run this fixture with the offline browser test.');
}

$app = require $root.'/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.example');
$request = Request::create('http://localhost/__synthetic/recorded-course-carousel-focus');
$app->instance('request', $request);

/** @var Kernel $kernel */
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

$variant = ($argv[1] ?? '') === 'light' ? 'light' : 'dark';

Route::get('/__synthetic/recorded-course-carousel-focus', function () use ($variant) {
    $courses = collect(range(1, 12))->map(fn (int $number) => (new Course)
        ->forceFill(['title' => 'Учебный курс '.$number, 'slug' => 'fixture-'.$number])
        ->setRelation('categories', collect())
        ->setRelation('tariffs', collect()));

    return Blade::render(<<<'BLADE'
        <!doctype html>
        <html lang="ru">
          <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            @vite(['resources/css/app.css', 'resources/js/alpine-standalone.js'])
          </head>
          <body>
            <x-courses-recorded-mini :courses="$courses" :variant="$variant" />
            <a href="/after-carousel">После карусели</a>
          </body>
        </html>
        BLADE, ['courses' => $courses, 'variant' => $variant], deleteCachedView: true);
});

$response = $kernel->handle($request);
if ($response->getStatusCode() !== 200 || ! str_contains((string) $response->getContent(), 'Учебный курс 12')) {
    fwrite(STDERR, 'Fixture guest GET failed: '.$response->getStatusCode().PHP_EOL);
    exit(1);
}

echo $response->getContent();
$kernel->terminate($request, $response);
