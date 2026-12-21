<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ProductDoc;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ProductDocsCatalogReadQueriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_and_full_catalog_share_one_ordered_read_per_request(): void
    {
        Http::preventStrayRequests();
        Process::fake();
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        $this->doc('fixture-match', 'Я — учебная подсказка', 10);
        $this->doc('fixture-index', 'А — учебный указатель', 10);
        $this->doc('fixture-hidden', 'Скрытая подсказка', 0, false);

        $this->getCatalog('?q='.urlencode('подсказка'))
            ->assertSeeInOrder([
                'Результаты',
                'Я — учебная подсказка',
                'Книга',
                'А — учебный указатель',
                'Я — учебная подсказка',
            ])
            ->assertDontSee('Скрытая подсказка');

        $this->doc('fixture-fresh', 'Новая инструкция', 5);

        $this->getCatalog('?q='.urlencode('несуществующий запрос'))
            ->assertSee('Ничего не найдено.')
            ->assertSeeInOrder(['Новая инструкция', 'А — учебный указатель', 'Я — учебная подсказка'])
            ->assertDontSee('Скрытая подсказка');

        $this->getCatalog()
            ->assertDontSee('>Результаты<', false)
            ->assertSeeInOrder(['Новая инструкция', 'А — учебный указатель', 'Я — учебная подсказка']);

        Process::assertNothingRan();
    }

    private function doc(string $slug, string $title, int $sort, bool $active = true): void
    {
        ProductDoc::factory()->create([
            'slug' => $slug,
            'title' => $title,
            'description' => null,
            'audience' => 'ops',
            'route_name' => null,
            'url_path' => '/fixture/'.$slug,
            'faq_fragment' => null,
            'source_path' => null,
            'quiz_audience' => null,
            'sort_order' => $sort,
            'is_active' => $active,
        ]);
    }

    private function getCatalog(string $query = ''): TestResponse
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $response = $this->get('/admin/documentation'.$query)->assertOk();
            $reads = collect(DB::getQueryLog())->filter(fn (array $entry): bool => preg_match(
                '/\bfrom\s+["\x60]?product_docs\b/i',
                $entry['query'],
            ) === 1);
            $this->assertCount(1, $reads);

            return $response;
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
