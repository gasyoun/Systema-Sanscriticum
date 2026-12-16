<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\CourseWaitlistItem;
use App\Models\Tariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class DigitalLiteracyWaitlistPriceTest extends TestCase
{
    use RefreshDatabase;

    public function test_collecting_card_labels_the_existing_price_for_all_twelve_lessons_without_opening_checkout(): void
    {
        $item = $this->intake();
        $tariff = Tariff::factory()->for($item->course)->create([
            'type' => 'full',
            'price' => 25000,
            'is_active' => false,
        ]);

        $listing = $this->get(route('shop.waitlist'))->assertOk();
        $card = (new Crawler($listing->getContent()))->filter('#wl-tsifrovaya-gramotnost');
        $this->assertStringContainsString('25 000 ₽ за весь курс (12 занятий)', $card->text());
        $this->assertCount(1, $card->filter('[data-waitlist-vote="tsifrovaya-gramotnost"]'));
        $this->assertCount(0, $card->filter('a[href*="/checkout/"]'));

        $page = $this->get(route('shop.course.show', $item->course->slug))->assertOk();
        $this->assertCount(0, (new Crawler($page->getContent()))->filter('a[href*="/checkout/"]'));
        $this->assertSame(CourseWaitlistItem::STATUS_COLLECTING, $item->fresh()->status);
        $this->assertFalse($tariff->fresh()->is_active);
        $this->get(route('checkout.show', $tariff))->assertNotFound();
        $this->assertDatabaseCount('payments', 0);

        $this->get(route('api.public.waitlist'))
            ->assertOk()
            ->assertJsonPath('data.0.price', 25000);
    }

    public function test_full_course_label_does_not_follow_a_different_price_or_lesson_count(): void
    {
        $item = $this->intake();
        $item->update(['block_price_rub' => 10000]);

        $this->get(route('shop.waitlist'))->assertOk()
            ->assertSee('10 000 ₽')
            ->assertDontSee('за весь курс (12 занятий)');

        $item->update(['block_price_rub' => 25000]);
        $item->course->update(['lessons_count' => 16]);

        $this->get(route('shop.waitlist'))->assertOk()
            ->assertSee('25 000 ₽')
            ->assertDontSee('за весь курс (12 занятий)');
    }

    public function test_same_price_for_an_unrelated_waitlist_item_is_not_relabelled(): void
    {
        $item = $this->intake();
        $item->update(['slug' => 'other-course']);

        $this->get(route('shop.waitlist'))->assertOk()
            ->assertSee('25 000 ₽')
            ->assertDontSee('за весь курс (12 занятий)');
    }

    private function intake(): CourseWaitlistItem
    {
        config(['features.waitlist_voting' => true]);

        $course = Course::factory()->create([
            'slug' => 'cifrovaia-gramotnost',
            'title' => 'Цифровая грамотность',
            'lessons_count' => 12,
            'is_visible' => true,
        ]);

        return CourseWaitlistItem::query()->create([
            'slug' => 'tsifrovaya-gramotnost',
            'course_title' => 'Цифровая грамотность',
            'teacher_name' => 'Преподаватель',
            'course_id' => $course->id,
            'block_price_rub' => 25000,
        ]);
    }
}
