<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class PublicPromoLandmarkTest extends TestCase
{
    use RefreshDatabase;

    public function test_built_promo_page_places_content_in_one_main_landmark_for_guests(): void
    {
        $page = LandingPage::create([
            'slug' => 'synthetic-promo-landmark',
            'title' => 'Синтетический лендинг',
            'is_active' => true,
            'content' => [[
                'type' => 'audience_block',
                'data' => [
                    'title' => 'Кому подходит синтетический курс',
                    'items' => [['title' => 'Синтетическая аудитория']],
                ],
            ]],
        ]);

        $response = $this->get(route('promo.show', $page->slug))->assertOk();
        $html = new Crawler($response->getContent());

        $this->assertCount(1, $html->filter('main, [role="main"]'));
        $main = $html->filter('body > main.builder-sections');
        $this->assertCount(1, $main);
        $this->assertSame('Кому подходит синтетический курс', $main->filter('section h2')->text());
        $this->assertCount(1, $html->filter('body > header'));
        $this->assertCount(1, $html->filter('body > footer'));
    }

    public function test_malformed_builder_rows_do_not_hide_valid_surrounding_content(): void
    {
        $page = LandingPage::create([
            'slug' => 'synthetic-promo-malformed-rows',
            'title' => 'Синтетический лендинг',
            'is_active' => true,
            'is_listed' => false,
            'content' => [
                [
                    'type' => 'audience_block',
                    'data' => ['title' => 'Первый корректный блок', 'items' => [['title' => 'Синтетическая аудитория А']]],
                ],
                null,
                ['type' => 'audience_block'],
                ['data' => ['title' => 'Не отображать без типа']],
                ['type' => 'unknown_old_fixture_block', 'data' => ['title' => 'Не отображать неизвестный тип']],
                ['type' => 'audience_block', 'data' => 'Не отображать строковые данные'],
                ['type' => 'audience_block', 'data' => []],
                [
                    'type' => 'audience_block',
                    'data' => ['title' => 'Второй корректный блок', 'items' => [['title' => 'Синтетическая аудитория Б']]],
                ],
            ],
        ]);

        $response = $this->get(route('promo.show', $page->slug))
            ->assertOk()
            ->assertSeeInOrder([
                'Первый корректный блок',
                'Синтетическая аудитория А',
                'Второй корректный блок',
                'Синтетическая аудитория Б',
            ])
            ->assertDontSee('Не отображать без типа')
            ->assertDontSee('Не отображать неизвестный тип')
            ->assertDontSee('Не отображать строковые данные');
        $main = (new Crawler($response->getContent()))->filter('body > main.builder-sections');
        $this->assertCount(1, $main);
        $this->assertSame(
            ['Первый корректный блок', 'Второй корректный блок'],
            $main->filter('section h2')->each(fn (Crawler $heading): string => $heading->text()),
        );
    }
}
