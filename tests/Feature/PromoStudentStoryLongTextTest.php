<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PromoStudentStoryLongTextTest extends TestCase
{
    use RefreshDatabase;

    public function test_story_author_name_and_city_can_wrap_inside_the_card(): void
    {
        $name = 'Александра Александровско-Преображенская';
        $city = 'Петропавловск-Камчатский';
        $page = LandingPage::create([
            'slug' => 'public-student-story-reflow',
            'title' => 'Синтетический лендинг',
            'is_active' => true,
            'content' => [[
                'type' => 'student_story_block',
                'data' => ['stories' => [[
                    'name' => $name,
                    'city' => $city,
                    'path' => 'Тестовое описание.',
                ]]],
            ]],
        ]);

        $response = $this->get(route('promo.show', $page->slug))->assertOk()->assertSee('Тестовое описание.');
        $html = new Crawler($response->getContent());
        $title = $html->filter('#istorii article h3');
        $this->assertCount(1, $title);
        $this->assertSame($name, $title->text());

        $details = $title->ancestors()->first();
        $this->assertSame($city, $details->filter('p')->text());
        $classes = explode(' ', preg_replace('/\s+/', ' ', (string) $details->attr('class')));
        $this->assertContains('min-w-0', $classes);
        $this->assertContains('break-words', $classes);
    }
}
