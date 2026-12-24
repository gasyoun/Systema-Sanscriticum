<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class StudentTestimonialRatingGroupTest extends TestCase
{
    use RefreshDatabase;

    public function test_optional_rating_has_its_visible_group_label_without_changing_the_form(): void
    {
        Http::preventStrayRequests();
        config(['features.student_testimonials' => true]);
        $response = $this->actingAs(User::factory()->create())
            ->get(route('student.testimonial.create'))
            ->assertOk();

        $form = (new Crawler($response->getContent()))->filter('#testimonial-form');
        $this->assertCount(1, $form);
        $rating = $form->filter('fieldset')
            ->reduce(fn (Crawler $field): bool => $field->filter('input[name="rating"]')->count() > 0);
        $this->assertCount(1, $rating);
        $this->assertSame('Оценка (необязательно)', $rating->children('legend')->text());
        $this->assertNull($rating->attr('disabled'));
        $choices = $rating->filter('input[type="radio"][name="rating"]');
        $this->assertSame(['1', '2', '3', '4', '5'], $choices->each(fn (Crawler $choice): ?string => $choice->attr('value')));
        $this->assertCount(0, $rating->filter('input[required], input[checked], input[disabled]'));
        $this->assertCount(1, $form->filter('input[name="consent"][required]'));
        $this->assertCount(0, $rating->filter('input[name="consent"]'));
        $this->assertSame(route('student.testimonial.store'), $form->attr('action'));
        $this->assertSame('post', $form->attr('method'));
        $this->assertSame('multipart/form-data', $form->attr('enctype'));
        $this->assertDatabaseCount('testimonials', 0);
        $this->assertDatabaseCount('activity_events', 0);
    }
}
