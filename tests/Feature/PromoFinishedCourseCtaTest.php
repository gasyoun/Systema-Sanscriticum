<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\LandingPage;
use App\Models\Tariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PromoFinishedCourseCtaTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_purchase_text_requires_an_active_tariff(): void
    {
        $cases = [
            'available' => [true, true, 'Купить запись курса', 'Купить запись курса'],
            'unavailable' => [true, false, null, 'Подробнее о курсе'],
            'custom' => [true, false, 'О программе курса', 'О программе курса'],
            'hidden' => [false, true, 'Купить запись курса', null],
        ];

        foreach ($cases as $slug => [$visible, $active, $text, $expected]) {
            $course = Course::factory()->create(['format' => 'recorded', 'is_visible' => $visible]);
            Tariff::factory()->create(['course_id' => $course->id, 'is_active' => $active]);
            $promo = LandingPage::create([
                'title' => 'Синтетический завершённый курс',
                'slug' => 'finished-cta-'.$slug,
                'is_active' => true,
                'is_listed' => false,
                'content' => [
                    [
                        'type' => 'course_finished_block',
                        'data' => ['course_id' => $course->id, 'button_text' => $text],
                    ],
                ],
            ]);

            $response = $this->get('/'.$promo->slug)->assertOk();
            $url = route('shop.course.show', $course->slug);
            $link = (new Crawler($response->getContent()))->filterXPath('//a[@href="'.$url.'"]');

            if ($expected === null) {
                $this->assertCount(0, $link, $slug);
            } else {
                $this->assertCount(1, $link, $slug);
                $this->assertSame($expected, $link->text(), $slug);
            }
        }
    }
}
