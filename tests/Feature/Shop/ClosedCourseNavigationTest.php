<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\CourseWaitlistItem;
use App\Models\Lesson;
use App\Models\Schedule;
use App\Models\Tariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class ClosedCourseNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_closed_course_with_inactive_tariff_links_to_the_catalog_at_both_ends(): void
    {
        $course = Course::factory()->create();
        Tariff::factory()->for($course)->create(['is_active' => false]);

        $response = $this->get(route('shop.course.show', $course->slug))
            ->assertOk()
            ->assertSee('Набор закрыт')
            ->assertDontSee('Выбрать тариф');

        $page = new Crawler($response->getContent());
        $payment = $page->filter('[data-analytics="tech-payment"]');
        $this->assertStringContainsString('Сейчас выбрать тариф на этой странице нельзя.', $payment->text());
        $this->assertStringNotContainsString('Как проходит оплата', $payment->text());
        $this->assertStringContainsString('Технические требования', $payment->text());
        $this->assertCount(1, $page->filter('[data-testid="course-hero-actions"] a[href="/online/format/recorded"]'));
        $this->assertCount(1, $page->filter('[data-analytics="final-cta"] a[href="/online/format/recorded"]'));
        $this->get('/online/format/recorded')->assertOk();
    }

    public function test_closed_course_still_links_to_a_published_sample(): void
    {
        $course = Course::factory()->create();
        Lesson::factory()->for($course)->create(['is_preview' => true, 'is_published' => true]);

        $this->get(route('shop.course.show', $course->slug))
            ->assertOk()
            ->assertSee('href="#sample"', false)
            ->assertSee('id="sample"', false)
            ->assertDontSee('Выбрать тариф');
    }

    public function test_waitlist_keeps_its_join_action_and_tariff_section_anchor(): void
    {
        config(['features.waitlist_voting' => true]);
        $course = Course::factory()->create();
        CourseWaitlistItem::query()->create([
            'slug' => 'test-waitlist-cta',
            'course_title' => $course->title,
            'teacher_name' => 'Преподаватель',
            'course_id' => $course->id,
        ]);

        $response = $this->get(route('shop.course.show', $course->slug))
            ->assertOk()
            ->assertSee('data-testid="course-hero-waitlist"', false)
            ->assertSee('Перейти к листу ожидания')
            ->assertDontSee('Набор закрыт');

        $page = new Crawler($response->getContent());
        $this->assertCount(1, $page->filter('[data-analytics="final-cta"] a[href="#tariffs"]'));
        $payment = $page->filter('[data-analytics="tech-payment"]');
        $this->assertStringContainsString('Деньги на этом шаге не списываются.', $payment->text());
        $this->assertStringNotContainsString('Как проходит оплата', $payment->text());
    }

    public function test_linked_recording_keeps_the_tariff_section_reachable_without_own_tariffs(): void
    {
        $course = Course::factory()->live()->create();
        $recording = Course::factory()->create(['recording_of_course_id' => $course->id]);
        Tariff::factory()->for($recording)->create();

        $response = $this->get(route('shop.course.show', $course->slug))
            ->assertOk()
            ->assertSee(route('shop.course.show', $recording->slug), false);

        $page = new Crawler($response->getContent());
        $this->assertCount(1, $page->filter('[data-analytics="final-cta"] a[href="#tariffs"]'));
    }

    public function test_trial_booking_stays_reachable_without_course_tariffs(): void
    {
        $course = Course::factory()->live()->create();
        $session = Schedule::create([
            'title' => 'Пробное занятие',
            'start' => now()->addDay(),
            'course_id' => $course->id,
        ]);
        $course->update(['trial_price' => 1000, 'trial_schedule_id' => $session->id]);

        $response = $this->get(route('shop.course.show', $course->slug))
            ->assertOk()
            ->assertSee('Купить пробное');

        $page = new Crawler($response->getContent());
        $this->assertCount(1, $page->filter('[data-analytics="final-cta"] a[href="#tariffs"]'));
    }

    public function test_enrollment_and_paid_recordings_keep_their_existing_checkout_links(): void
    {
        config(['features.course_recordings_sales' => true]);

        foreach (['enrolling', 'recorded'] as $format) {
            $recorded = $format === 'recorded';
            $course = Course::factory()->create(['format' => $format, 'is_completed' => $recorded]);
            $tariff = Tariff::factory()->for($course)->create(['is_recording' => $recorded]);

            $response = $this->get(route('shop.course.show', $course->slug))
                ->assertOk()
                ->assertSee('Выбрать тариф')
                ->assertSee($recorded ? 'Купить запись курса' : 'Записаться на курс')
                ->assertSee(route('checkout.show', $tariff->id), false)
                ->assertDontSee('Набор закрыт');
            $payment = (new Crawler($response->getContent()))->filter('[data-analytics="tech-payment"]');
            $this->assertStringContainsString('Как проходит оплата', $payment->text());
            $this->assertStringContainsString('Доступ к материалам открывается автоматически', $payment->text());
        }
    }
}
