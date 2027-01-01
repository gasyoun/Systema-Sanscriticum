<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportArticlesFromHtmlTest extends TestCase
{
    use RefreshDatabase;

    private function html(string $title): string
    {
        return '<!doctype html><html><head><title>'.e($title).'</title></head><body>'
            .'<h1 class="article-hero__title">'.e($title).' <em>подзаголовок</em></h1>'
            .'<main class="article-body"><p>Текст статьи.</p></main></body></html>';
    }

    public function test_delete_flag_preserves_the_source_file_of_a_skipped_article(): void
    {
        $name = 'import-delete-'.bin2hex(random_bytes(4));
        $relative = 'articles/'.$name.'.html';
        $absolute = public_path($relative);
        if (! is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0777, true);
        }
        file_put_contents($absolute, $this->html('Новый заголовок'));
        Article::create(['slug' => $name, 'title' => 'Старый заголовок', 'body' => 'Исходный текст']);

        try {
            $this->artisan('articles:import', ['--path' => $relative, '--delete' => true])->assertSuccessful();

            $this->assertFileExists($absolute);
            $this->assertSame('Старый заголовок', Article::where('slug', $name)->value('title'));
        } finally {
            if (is_file($absolute)) {
                unlink($absolute);
            }
        }
    }

    public function test_delete_flag_removes_the_source_file_after_a_successful_import(): void
    {
        $name = 'import-created-'.bin2hex(random_bytes(4));
        $relative = 'articles/'.$name.'.html';
        $absolute = public_path($relative);
        if (! is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0777, true);
        }
        file_put_contents($absolute, $this->html('Новая статья'));

        try {
            $this->artisan('articles:import', ['--path' => $relative, '--delete' => true])->assertSuccessful();

            $this->assertDatabaseHas('articles', ['slug' => $name, 'title' => 'Новая статья']);
            $this->assertFileDoesNotExist($absolute);
        } finally {
            if (is_file($absolute)) {
                unlink($absolute);
            }
        }
    }
}
