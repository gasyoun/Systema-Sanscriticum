<?php

declare(strict_types=1);

use App\Models\LandingPage;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;

$root = dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.example');
$console = $app->make(ConsoleKernel::class);
$console->bootstrap();

if (! $app->environment('testing')
    || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== ':memory:'
    || config('cache.default') !== 'array'
    || config('session.driver') !== 'array'
) {
    throw new RuntimeException('This fixture requires the isolated in-memory test environment.');
}

if ($console->call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException($console->output());
}

LandingPage::createQuietly([
    'title' => 'Учебные публикации',
    'slug' => 'hindi-publication-fixture',
    'is_active' => true,
    'content' => [[
        'type' => 'instructor_block',
        'data' => [
            'name' => 'Тестовый преподаватель',
            'role' => 'Автор курса',
            'publications' => [
                ['title' => 'Хинди. Начальный курс: Костина, Кокова, Рудин', 'type' => 'Книга'],
                [
                    'title' => 'Длинное название второй публикации для проверки прежнего трёхстрочного отображения статьи',
                    'type' => 'Статья',
                    'url' => 'https://publisher.test/catalog/article',
                ],
            ],
        ],
    ]],
]);

$http = $app->make(HttpKernel::class);
$request = Request::create('https://publication.test/hindi-publication-fixture');
$response = $http->handle($request);

if ($response->getStatusCode() !== 200) {
    throw new RuntimeException('Synthetic guest GET failed: '.$response->getStatusCode());
}

echo $response->getContent();
