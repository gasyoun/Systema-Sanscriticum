<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\Payment;
use App\Models\StudentDiscount;
use App\Models\Tariff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class FullTariffBadgeTest extends TestCase
{
    use RefreshDatabase;

    public static function fullPrices(): array
    {
        return ['costs more than the blocks' => [16500], 'matches their sum' => [12000]];
    }

    #[DataProvider('fullPrices')]
    public function test_both_tabs_show_the_guest_price_without_promising_savings(int $price): void
    {
        $course = Course::factory()->create();
        $full = Tariff::factory()->for($course)->create(['price' => $price]);
        $blocks = [];
        foreach ([1, 2] as $number) {
            $blocks[] = Tariff::factory()->for($course)->block($number)->create(['price' => 6000]);
        }

        $html = $this->get(route('shop.course.show', $course))->assertOk()->getContent();
        $page = new Crawler($html);
        $cards = $page->filter('[data-testid="full-tariff-card"]');
        $this->assertCount(2, $cards);
        foreach ($cards as $node) {
            $card = new Crawler($node);
            $this->assertStringContainsString(number_format($price, 0, '.', ' ').' ₽', $card->text());
            $this->assertSame(route('checkout.show', $full), $card->filter('a')->attr('href'));
            $this->assertStringNotContainsString('ВЫГОДНО', $card->text());
        }
        foreach ($blocks as $block) {
            $this->assertCount(1, $page->filter('#tariffs a[href="'.route('checkout.show', $block).'"]'));
        }
    }

    public function test_an_actual_student_discount_still_shows_its_amount_and_checkout_link(): void
    {
        $course = Course::factory()->create();
        $full = Tariff::factory()->for($course)->create(['price' => 10000]);
        $user = User::factory()->create();
        StudentDiscount::create([
            'user_id' => $user->id, 'course_id' => $course->id,
            'type' => StudentDiscount::TYPE_PERCENT, 'value' => 10, 'is_active' => true,
        ]);

        $html = $this->actingAs($user)->get(route('shop.course.show', $course))->assertOk()->getContent();
        $card = (new Crawler($html))->filter('[data-testid="full-tariff-card"]');
        $this->assertCount(1, $card);
        $this->assertStringContainsString('Скидка -10%', $card->text());
        $this->assertStringContainsString('9 000 ₽', $card->text());
        $this->assertStringContainsString('10 000 ₽', $card->text());
        $this->assertSame(route('checkout.show', $full), $card->filter('a')->attr('href'));
    }

    public function test_purchased_cards_do_not_report_the_new_list_price_as_the_amount_paid(): void
    {
        Http::preventStrayRequests();
        $course = Course::factory()->create();
        $full = Tariff::factory()->for($course)->create(['price' => 7500]);
        Tariff::factory()->for($course)->block(1)->create();
        Tariff::factory()->for($course)->block(2)->create();
        $user = User::factory()->create();

        Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => $full->price,
            'tariff' => 'full',
            'status' => 'paid',
        ]));
        $full->update(['price' => 12000]);

        $html = $this->actingAs($user)->get(route('shop.course.show', $course))->assertOk()->getContent();
        $cards = (new Crawler($html))->filter('[data-testid="full-tariff-card"]');
        $this->assertCount(2, $cards);
        foreach ($cards as $node) {
            $card = new Crawler($node);
            $this->assertStringContainsString('Доступ открыт', $card->text());
            $this->assertSame(route('student.course', $course->slug), $card->filter('a')->attr('href'));
            $this->assertStringNotContainsString('Оплачено: 12 000 ₽', $card->text());
        }
    }
}
