<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ArticleCategory;
use App\Support\ArticlesCatalogUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class PublicArticleSearchLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_field_has_a_persistent_native_label_with_or_without_filters(): void
    {
        Http::preventStrayRequests();
        $category = ArticleCategory::create(['name' => 'Учебная рубрика', 'slug' => 'fixture-category']);
        foreach ([['/s', '', null], [ArticlesCatalogUrl::build($category->slug, 'тема & пример'), 'тема & пример', $category->slug]] as [$url, $query, $categorySlug]) {
            $response = $this->get($url)->assertOk();
            $page = new Crawler($response->getContent());
            $form = $page->filter('form[action="'.route('articles.index').'"]');
            $this->assertSame('GET', $form->attr('method'));
            $this->assertSame('Поиск', $form->filter('h4 label[for="article-search"]')->text());
            $input = $form->filter('input#article-search[type="search"][name="q"]');
            $this->assertCount(1, $input);
            $this->assertSame($query, $input->attr('value'));
            $categoryField = $form->filter('input[type="hidden"][name="category"]');
            $this->assertCount($categorySlug ? 1 : 0, $categoryField);
            if ($categorySlug) {
                $this->assertSame($categorySlug, $categoryField->attr('value'));
            }
        }
    }
}
