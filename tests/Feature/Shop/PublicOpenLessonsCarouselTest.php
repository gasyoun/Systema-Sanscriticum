<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicOpenLessonsCarouselTest extends TestCase
{
    use RefreshDatabase;

    public function test_focus_is_tied_to_the_active_slide_not_to_the_number_of_archive_cards(): void
    {
        $section = $this->renderOpenArchiveWith(6);
        $slides = $section->filterXPath('//div[@*[name()="x-bind:inert"]]');

        $this->assertCount(2, $slides);
        foreach ($slides as $pageIndex => $slide) {
            $this->assertSame("slide !== {$pageIndex}", $slide->getAttribute('x-bind:inert'));
            $this->assertFalse($slide->hasAttribute('inert'), 'Without JavaScript the original markup remains usable.');
            $cards = (new Crawler($slide))->filter('button h3');
            $first = $pageIndex * 3 + 1;
            $this->assertSame(
                array_map(fn (int $number) => 'Публичная запись '.$number, range($first, $first + 2)),
                $cards->each(fn (Crawler $card) => $card->text()),
            );
        }
    }

    public function test_a_single_page_of_archive_cards_needs_no_focus_management(): void
    {
        $section = $this->renderOpenArchiveWith(2);

        $this->assertCount(0, $section->filterXPath('//div[@*[name()="x-bind:inert"]]'));
        $this->assertCount(2, $section->filter('button h3'));
    }

    public function test_guest_two_platform_lesson_has_both_player_options(): void
    {
        Http::preventStrayRequests();
        $course = Course::factory()->create();
        Lesson::factory()->for($course)->free()->create([
            'title' => 'Публичная запись теста',
            'lesson_date' => now()->subDay(),
            'show_on_main' => true,
            'youtube_url' => 'https://www.youtube.com/watch?v=A0000000001',
            'rutube_url' => 'https://rutube.ru/video/00000000000000000000000000000001/',
        ]);
        $response = $this->get('/')->assertOk();
        $page = new Crawler($response->getContent());
        $card = $page->filterXPath('//button[.//h3[normalize-space(.)="Публичная запись теста"]]');
        $this->assertCount(1, $card);
        $this->assertMatchesRegularExpression('/@click="open\((?=[^"]*youtube)(?=[^"]*rutube)[^"]+\)"/', $response->getContent());
    }

    private function renderOpenArchiveWith(int $count): Crawler
    {
        Http::preventStrayRequests();
        $course = Course::factory()->create();
        for ($i = 1; $i <= $count; $i++) {
            Lesson::factory()->for($course)->free()->create([
                'title' => 'Публичная запись '.$i,
                'lesson_date' => now()->subDays($i),
                'show_on_main' => true,
                'youtube_url' => 'https://www.youtube.com/watch?v=A000000000'.$i,
            ]);
        }

        $response = $this->get('/')->assertOk();

        return (new Crawler($response->getContent()))
            ->filterXPath('//section[.//h2[normalize-space(.)="Бесплатные беседы вокруг санскрита"]]');
    }
}
