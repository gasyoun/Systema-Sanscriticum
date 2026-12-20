<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PromoWebinarSpotlightContrastTest extends TestCase
{
    use RefreshDatabase;

    public function test_webinar_topic_numbers_and_titles_keep_dark_text_in_the_spotlight(): void
    {
        $page = LandingPage::create([
            'slug' => 'webinar-spotlight-contrast',
            'title' => 'Тестовый лендинг',
            'is_active' => true,
            'content' => [[
                'type' => 'webinar_topics_spotlight_block',
                'data' => [
                    'title' => 'Темы тестового вебинара',
                    'topics' => [
                        ['title' => 'Первая тема', 'description' => 'Первая аннотация'],
                        ['title' => 'Вторая тема', 'description' => 'Вторая аннотация'],
                    ],
                ],
            ]],
        ]);

        $response = $this->get(route('promo.show', $page->slug))->assertOk();
        $browser = new Crawler($response->getContent());
        $spotlight = $browser->filter('.builder-sections section')->reduce(
            fn (Crawler $section): bool => $section->filter('h2')->count() > 0
                && $section->filter('h2')->text() === 'Темы тестового вебинара',
        );
        $this->assertCount(1, $spotlight);

        $titles = $spotlight->filter('h3');
        $this->assertSame(
            ['Первая тема', 'Вторая тема'],
            $titles->each(fn (Crawler $title): string => $title->text()),
        );

        $titles->each(function (Crawler $title, int $index): void {
            $number = $title->ancestors()->eq(1)->children()->first();
            $this->assertSame(sprintf('%02d', $index + 1), $number->text());
            $numberClasses = explode(' ', preg_replace('/\s+/', ' ', (string) $number->attr('class')));
            $titleClasses = explode(' ', preg_replace('/\s+/', ' ', (string) $title->attr('class')));
            $this->assertContains('bg-brand', $numberClasses);
            $this->assertContains('text-[#101010]', $numberClasses);
            $this->assertContains('text-[#101010]', $titleClasses);
            $this->assertNotContains('group-hover:text-brand', $titleClasses);
        });

        $this->assertStringContainsString('Первая аннотация', $spotlight->text());
        $this->assertStringContainsString('Вторая аннотация', $spotlight->text());
    }
}
