<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PromoAudienceEmptyContentTest extends TestCase
{
    use RefreshDatabase;

    public function test_audience_section_is_omitted_when_no_card_has_text(): void
    {
        foreach ([[], [['title' => '', 'description' => " \n\t"]]] as $index => $items) {
            $page = $this->landing('empty-'.$index, $items);
            $html = $this->get(route('promo.show', $page->slug))->assertOk()
                ->assertDontSee('Для кого пробный курс')
                ->assertSee('Синтетический лендинг');
            $this->assertCount(0, (new Crawler($html->getContent()))->filter('.builder-sections section'));
        }
    }

    public function test_audience_keeps_title_only_and_description_only_cards_in_order(): void
    {
        $page = $this->landing('mixed', [
            ['title' => '', 'description' => ''],
            ['title' => 'Ученики с опытом'],
            ['title' => '  ', 'description' => "\n  \t"],
            ['description' => 'Подходит изучающим в своём темпе.'],
            ['title' => '0'],
        ]);

        $response = $this->get(route('promo.show', $page->slug))->assertOk()
            ->assertSeeInOrder(['Ученики с опытом', 'Подходит изучающим в своём темпе.']);
        $section = (new Crawler($response->getContent()))->filter('.builder-sections section');
        $this->assertCount(1, $section);
        $this->assertSame('Для кого пробный курс', $section->filter('h2')->text());
        $this->assertSame(['Ученики с опытом', '0'], $section->filter('h3')->each(
            fn (Crawler $heading): string => $heading->text(),
        ));
        $this->assertSame(['01', '02', '03'], $section->filter('.select-none')->each(
            fn (Crawler $number): string => $number->text(),
        ));
    }

    private function landing(string $suffix, array $items): LandingPage
    {
        return LandingPage::create([
            'slug' => 'promo-audience-'.$suffix,
            'title' => 'Синтетический лендинг',
            'is_active' => true,
            'content' => [[
                'type' => 'audience_block',
                'data' => ['title' => 'Для кого пробный курс', 'items' => $items],
            ]],
        ]);
    }
}
