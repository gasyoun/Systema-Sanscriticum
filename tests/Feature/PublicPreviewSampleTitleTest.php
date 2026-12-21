<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class PublicPreviewSampleTitleTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_preview_card_allows_the_full_title_to_wrap(): void
    {
        $course = Course::factory()->create([
            'slug' => 'synthetic-preview-title',
            'is_visible' => true,
            'format' => 'recorded',
        ]);
        $title = 'Вводное занятие: деванагари, огласовки, придыхательные согласные и чтение первого отрывка из «Сказания о Нале»';
        Lesson::factory()->for($course)->create([
            'title' => $title,
            'is_preview' => true,
            'is_published' => true,
        ]);

        $response = $this->get(route('shop.course.show', $course->slug))->assertOk();
        $card = (new Crawler($response->getContent()))->filter('#sample a');
        $this->assertCount(1, $card);
        $this->assertSame(route('shop.course.preview', $course->slug), $card->attr('href'));

        $label = $card->filter('.text-lg');
        $this->assertCount(1, $label);
        $this->assertSame($title, $label->text());
        $classes = explode(' ', $label->attr('class'));
        $this->assertNotContains('truncate', $classes);
        $this->assertContains('wrap-anywhere', $classes);
    }
}
