<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\ArticleCategoryResource;
use App\Models\ArticleCategory;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ArticleCategoryListOrderTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('directions')]
    public function test_equal_numeric_priorities_are_sorted_by_name(?string $direction, array $expected): void
    {
        Http::preventStrayRequests();
        foreach ([
            ['Фонетика', 'fixture-phonetics', 10],
            ['Грамматика', 'fixture-grammar', 10],
            ['Чтение', 'fixture-reading', 1],
            ['Артикуляция', 'fixture-articulation', 20],
            ['Грамматика', 'fixture-grammar-b', 10],
        ] as [$name, $slug, $sortOrder]) {
            ArticleCategory::query()->create(['name' => $name, 'slug' => $slug, 'sort_order' => $sortOrder]);
        }

        $url = ArticleCategoryResource::getUrl('index');
        if ($direction !== null) {
            $url .= '?'.http_build_query(['tableSortColumn' => 'sort_order', 'tableSortDirection' => $direction]);
        }
        $response = $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]))
            ->get($url)
            ->assertOk();

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $slugs = [];
        foreach ($xpath->query('//table/tbody/tr/td[contains(@class, "fi-table-cell-slug")]') as $cell) {
            $slugs[] = $xpath->evaluate('normalize-space(.)', $cell);
        }

        $this->assertSame($expected, $slugs);
    }

    public static function directions(): array
    {
        $ascending = ['fixture-reading', 'fixture-grammar', 'fixture-grammar-b', 'fixture-phonetics', 'fixture-articulation'];
        $descending = ['fixture-articulation', 'fixture-grammar', 'fixture-grammar-b', 'fixture-phonetics', 'fixture-reading'];

        return [
            'default' => [null, $ascending],
            'ascending by priority' => ['asc', $ascending],
            'descending by priority' => ['desc', $descending],
        ];
    }
}
