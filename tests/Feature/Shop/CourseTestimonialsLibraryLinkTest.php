<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\Testimonial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class CourseTestimonialsLibraryLinkTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function course_review_teaser_names_the_general_library_without_a_course_count(): void
    {
        $course = Course::factory()->create(['slug' => 'synthetic-course-review-library']);
        $this->attachReview($course, 'Синтетический отзыв курса № 1', 1);
        $this->attachReview($course, 'Синтетический отзыв курса № 2', 2);
        $this->attachReview($course, 'Синтетический отзыв курса № 3', 3);
        $this->attachReview($course, 'Скрытый синтетический отзыв', 4, false);
        $otherCourse = Course::factory()->create(['slug' => 'synthetic-other-course-review']);
        $this->attachReview($otherCourse, 'Синтетический отзыв о другом курсе', 1);

        $response = $this->get(route('shop.course.show', $course->slug))->assertOk();
        $teaser = (new Crawler($response->getContent()))->filter('[data-analytics="testimonials"]');
        $this->assertCount(1, $teaser);
        $this->assertSame(
            ['Синтетический отзыв курса № 1', 'Синтетический отзыв курса № 2'],
            $teaser->filter('blockquote')->each(fn (Crawler $quote): string => $quote->text()),
        );

        $links = $teaser->filter('a');
        $this->assertCount(1, $links);
        $this->assertSame('Библиотека отзывов об обучении', $links->text());
        $href = $links->attr('href');
        $this->assertSame(route('shop.testimonials.library'), $href);

        $library = $this->get($href)->assertOk();
        $quotes = (new Crawler($library->getContent()))->filter('[data-glx-source] blockquote')
            ->each(fn (Crawler $quote): string => $quote->text());
        $this->assertContains('Синтетический отзыв курса № 3', $quotes);
        $this->assertContains('Синтетический отзыв о другом курсе', $quotes);
        $this->assertNotContains('Скрытый синтетический отзыв', $quotes);
    }

    #[Test]
    public function two_visible_reviews_do_not_create_a_library_link_in_the_teaser(): void
    {
        $course = Course::factory()->create(['slug' => 'synthetic-course-review-two']);
        $this->attachReview($course, 'Первый видимый отзыв', 1);
        $this->attachReview($course, 'Второй видимый отзыв', 2);
        $this->attachReview($course, 'Скрытый синтетический отзыв', 3, false);

        $response = $this->get(route('shop.course.show', $course->slug))->assertOk();
        $teaser = (new Crawler($response->getContent()))->filter('[data-analytics="testimonials"]');
        $this->assertCount(1, $teaser);
        $this->assertCount(2, $teaser->filter('blockquote'));
        $this->assertCount(0, $teaser->filter('a'));
    }

    private function attachReview(Course $course, string $body, int $order, bool $visible = true): void
    {
        $course->testimonials()->attach($this->createReview($body, $visible), ['sort_order' => $order]);
    }

    private function createReview(string $body, bool $visible = true): Testimonial
    {
        return Testimonial::create([
            'author_name' => 'Синтетический автор',
            'body' => $body,
            'is_visible' => $visible,
        ]);
    }
}
