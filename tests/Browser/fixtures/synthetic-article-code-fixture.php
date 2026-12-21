<?php

use App\Models\Article;
use Illuminate\Contracts\Console\Kernel;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') ||
    config('database.default') !== 'sqlite' ||
    config('database.connections.sqlite.database') !== __DIR__.'/synthetic-article.sqlite' ||
    Article::query()->exists()) {
    throw new RuntimeException('Expected an empty private SQLite fixture database');
}
$example = 'const note = "Sandhi joins the ending of one word and the beginning of the next"; // explanatory example: read and copy this full line';
Article::createQuietly([
    'slug' => 'a5-synthetic-article-code',
    'title' => 'Синтетическая статья: движение звуков',
    'author_name' => 'Синтетический автор',
    'excerpt' => 'Вымышленный пример для проверки чтения.',
    'body' => '<div class="prose"><p>Пример записи комментария к изучаемому правилу.</p>'
        .'<pre id="fixture-long-code"><code>'.htmlspecialchars($example, ENT_QUOTES, 'UTF-8').'</code></pre>'
        .'<p>Короткий пример.</p><pre id="fixture-short-code"><code>rama</code></pre>'
        .'<p>Обычный абзац после примеров.</p></div>',
    'is_published' => true,
    'published_at' => now()->subDay(),
]);
