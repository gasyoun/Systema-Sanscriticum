<?php

// H9302 — offline renderer for the ten keyboard routes (5 student + 4 guest Blade
// routes; the fifth guest route, a lecture, is a static file served by the spec).
//
// Boots the real application in an isolated in-memory environment (sqlite
// :memory:, migrated, array cache/session/mail), signs in ONE synthetic user and
// handles real GET requests through the HTTP kernel. No server, no network, no
// writes outside memory. Output: one JSON line with the rendered HTML per route.
//
// Run only through tests/Browser/keyboard-routes-ten.spec.mjs.

declare(strict_types=1);

use App\Models\LandingPage;
use App\Models\User;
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
    || config('mail.default') !== 'array'
) {
    throw new RuntimeException('An isolated in-memory test environment is required.');
}

if ($console->call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException('In-memory migration failed: '.$console->output());
}

$student = User::factory()->create([
    'name' => 'Синтетический Студент',
    'email' => 'h9302-synthetic-student@example.test',
]);
if (method_exists($student, 'markEmailAsVerified')) {
    $student->markEmailAsVerified();
}

LandingPage::createQuietly([
    'title' => 'H9302 синтетические закрытые панели',
    'slug' => 'h9302-promo-heroes',
    'is_active' => true,
    'content' => [
        ['type' => 'new_paribok_hero', 'data' => ['title' => 'Синтетический герой с закрытой мобильной панелью']],
        ['type' => 'new_hero_with_form', 'data' => [
            'title' => 'Синтетический герой с закрытой мобильной формой',
            'form_title' => 'Поля синтетической закрытой формы',
            'button_text' => 'Открыть синтетическую форму',
        ]],
    ],
]);

$guest = ['P1' => '/', 'P2' => '/login', 'P3' => '/materialy', 'P4' => '/h9302-promo-heroes'];
$cabinet = ['S1' => '/dvaram', 'S2' => '/dvaram/help', 'S3' => '/dvaram/faq', 'S4' => '/messages', 'S5' => '/dvaram/koloda'];

$render = function (string $path) use ($app): array {
    $kernel = $app->make(HttpKernel::class);
    $request = Request::create('https://audit.test'.$path);
    $response = $kernel->handle($request);

    return ['status' => $response->getStatusCode(), 'html' => (string) $response->getContent()];
};

$routes = [];
foreach ($guest as $id => $path) {
    $routes[$id] = ['url' => $path, 'role' => 'guest'] + $render($path);
}

auth()->setUser($student);
foreach ($cabinet as $id => $path) {
    auth()->setUser($student);
    $routes[$id] = ['url' => $path, 'role' => 'student'] + $render($path);
}

$failed = array_filter($routes, fn (array $route) => $route['status'] !== 200);
if ($failed !== []) {
    throw new RuntimeException('Routes not rendered: '.json_encode(array_map(fn (array $route) => $route['status'], $failed)));
}

echo '__H9302_JSON__'.json_encode(['routes' => $routes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
