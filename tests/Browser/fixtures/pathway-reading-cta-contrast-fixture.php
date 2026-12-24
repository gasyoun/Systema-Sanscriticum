<?php

declare(strict_types=1);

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
    throw new RuntimeException('An isolated in-memory test environment is required.');
}

if ($console->call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException($console->output());
}

$http = $app->make(HttpKernel::class);
$response = $http->handle(Request::create('https://audit.test/online/put'));

if ($response->getStatusCode() !== 200) {
    throw new RuntimeException('Synthetic guest GET failed: '.$response->getStatusCode());
}

echo $response->getContent();
