<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicCourseStreamsEmptyAnchorTest extends TestCase
{
    use RefreshDatabase;

    public function test_schedule_cta_reaches_one_honest_empty_section_when_no_streams_are_configured(): void
    {
        $page = $this->renderLanding('fixture-empty-streams', [
            $this->banner(),
            $this->streams(),
            $this->streams(),
        ]);

        $link = $page->filter('a[href="#streams"]');
        self::assertCount(1, $link);
        self::assertSame('Посмотреть расписание', $link->text());
        $target = $page->filter('section#streams');
        self::assertCount(1, $target);
        self::assertSame('-1', $target->attr('tabindex'));
        self::assertSame('Расписание потоков пока не опубликовано', $target->filter('h2')->text());
        self::assertCount(0, $target->filter('h3, a, button, form'));
    }

    public function test_empty_streams_without_a_matching_cta_stay_hidden(): void
    {
        $page = $this->renderLanding('fixture-empty-streams-unlinked', [
            $this->banner('#about'),
            $this->streams(),
        ]);

        self::assertCount(0, $page->filter('a[href="#streams"], #streams, #streams-empty-title'));
        self::assertCount(1, $page->filter('a[href="#about"]'));
    }

    public function test_existing_schedule_stays_the_only_anchor_target(): void
    {
        $page = $this->renderLanding('fixture-configured-streams', [
            $this->banner(),
            $this->streams(),
            $this->streams([
                ['name' => 'Декабрьский поток', 'schedule' => 'Ср 09:00', 'tariff_id' => 10101],
                ['name' => 'Январский поток', 'schedule' => 'Сб 11:00', 'tariff_id' => 10102],
            ]),
        ]);

        self::assertCount(1, $page->filter('a[href="#streams"]'));
        self::assertCount(1, $page->filter('#streams'));
        self::assertCount(0, $page->filter('#streams-empty-title'));
        self::assertSame(['Декабрьский поток', 'Январский поток'], $page->filter('#streams h3')->each(
            fn (Crawler $heading): string => $heading->text(),
        ));
    }

    private function renderLanding(string $slug, array $blocks): Crawler
    {
        LandingPage::create([
            'title' => 'Синтетическое расписание',
            'slug' => $slug,
            'is_active' => true,
            'content' => $blocks,
        ]);

        $html = (string) $this->get('/'.$slug)->assertOk()->getContent();

        return new Crawler($html);
    }

    private function banner(string $target = '#streams'): array
    {
        return [
            'type' => 'cta_banner_block',
            'data' => [
                'title' => 'Синтетические потоки',
                'subtitle' => 'График занятий.',
                'button_text' => 'Посмотреть расписание',
                'button_url' => $target,
            ],
        ];
    }

    private function streams(array $rows = []): array
    {
        return ['type' => 'course_streams_block', 'data' => ['streams' => $rows]];
    }

    public function test_two_configured_stream_sections_keep_one_canonical_fragment_and_all_cards(): void
    {
        $page = $this->renderLanding('fixture-multiple-configured-streams', [
            $this->banner(),
            $this->streams(),
            $this->streams([
                ['name' => 'Синтетический поток А', 'schedule' => 'Ср 09:00', 'tariff_id' => 10101],
            ]),
            $this->streams([
                ['name' => 'Синтетический поток Б', 'schedule' => 'Сб 11:00', 'tariff_id' => 10102, 'promo_code' => 'TEST'],
            ]),
            $this->streams(),
        ]);

        self::assertCount(1, $page->filter('a[href="#streams"]'));
        self::assertCount(1, $page->filter('section#streams'));
        self::assertCount(0, $page->filter('#streams-empty-title'));
        self::assertSame('Синтетический поток А', $page->filter('section#streams h3')->text());
        $firstHref = route('checkout.show', 10101);
        $secondHref = route('checkout.show', 10102).'?promo=TEST';
        self::assertCount(1, $page->filter('a[href="'.$firstHref.'"]'));
        self::assertCount(1, $page->filter('a[href="'.$secondHref.'"]'));
        self::assertCount(0, $page->filter('section#streams a[href="'.$secondHref.'"]'));
        self::assertCount(1, $page->filterXPath('//h3[normalize-space(.)="Синтетический поток Б"]'));
    }
}
