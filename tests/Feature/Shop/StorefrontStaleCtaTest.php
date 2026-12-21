<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\LandingPage;
use App\Models\MarketingSetting;
use App\Models\Schedule;
use App\Models\Tariff;
use App\Support\NextIntroSession;
use App\Support\StorefrontEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class StorefrontStaleCtaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-08-15 12:00:00');
        NextIntroSession::flushCache();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @test */
    public function homepage_hides_past_webinar_cta_date(): void
    {
        LandingPage::create([
            'title' => 'БЕСПЛАТНЫЙ ОНЛАЙН-ВЕБИНАР • 17 июня, 18:00 МСК',
            'slug' => 'webinar-grammatika',
            'is_active' => true,
            'is_listed' => true,
            'webinar_label' => 'Бесплатный эфир',
            'webinar_date' => Carbon::parse('2026-06-17 18:00:00'),
            'button_text' => 'Записаться',
        ]);

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString(StorefrontEvent::PAST_WEBINAR_LABEL, $html);
        $this->assertStringContainsString('webinar-grammatika', $html);
        $this->assertStringNotContainsString('17 июня', $html);
        $this->assertStringNotContainsString('17 июня, 18:00', $html);
    }

    public function test_homepage_and_landing_agree_on_finished_evidence_without_changing_links(): void
    {
        $course = Course::factory()->create(['is_visible' => true, 'slug' => 'finished-shop-fixture']);
        $finished = ['type' => 'course_finished_block', 'data' => [
            'course_id' => $course->id,
            'title' => 'Авторский заголовок записи',
            'button_text' => 'Авторская кнопка записи',
        ]];
        $landing = LandingPage::create([
            'title' => 'Завершённый курс',
            'slug' => 'finished-promo-fixture',
            'is_active' => true,
            'is_listed' => true,
            'button_text' => 'Записаться',
            'content' => [$finished],
        ]);
        $landingHref = url('/'.$landing->slug);
        $purchaseHref = route('shop.course.show', $course->slug);

        $assertPair = function (string $presentation, string $cta) use ($landingHref, $purchaseHref): void {
            $home = new Crawler($this->get('/')->assertOk()->getContent());
            $card = $home->filter('a[href="'.$landingHref.'"]');
            $this->assertCount(1, $card);
            $this->assertStringContainsString($cta, $card->text());

            $page = new Crawler($this->get($landingHref)->assertOk()->getContent());
            $block = $page->filter('section[data-course-presentation="'.$presentation.'"]');
            $this->assertCount(1, $block);
            $this->assertStringContainsString('Авторский заголовок записи', $block->text());
            $link = $block->filter('a[href="'.$purchaseHref.'"]');
            $this->assertCount(1, $link);
            $this->assertSame('Авторская кнопка записи', $link->text());
        };

        $assertPair('finished', 'О курсе');

        // Revisit the same previously cached landing after an editorial save.
        // Both blocks remain; contradictory evidence is not silently reclassified.
        $landing->update(['content' => [$finished, ['type' => 'status_block', 'data' => []]]]);
        $assertPair('conflict', 'Записаться');
    }

    public function test_finished_presentation_keeps_existing_storefront_precedence_and_defaults(): void
    {
        $finished = ['type' => 'course_finished_block', 'data' => []];
        $examples = [
            [[], 'unspecified', 'Записаться'],
            [['content' => [$finished]], 'finished', 'О курсе'],
            [['content' => [$finished], 'button_text' => 'Смотреть программу'], 'finished', 'Смотреть программу'],
            [['content' => [$finished], 'webinar_date' => now()->addDay()], 'conflict', 'Записаться'],
            [['content' => [$finished], 'title' => 'Вебинар 17 июня, 18:00', 'webinar_date' => now()->subDay()],
                'finished', 'Подробнее'],
        ];

        foreach ($examples as [$attrs, $presentation, $cta]) {
            $landing = new LandingPage($attrs + ['title' => 'Курс санскрита']);
            $this->assertSame($presentation, StorefrontEvent::coursePresentation($landing));
            $this->assertSame($cta, $landing->storefrontButtonText());
        }
    }

    /** @test */
    public function shop_empty_schedule_omits_fallback_date_placeholder(): void
    {
        $html = $this->get(route('shop.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-intro-source="empty"', $html);
        $this->assertStringContainsString('data-intro-has-date="0"', $html);
        $this->assertStringNotContainsString(NextIntroSession::FALLBACK_LABEL, $html);
        $this->assertStringNotContainsString('Ближайшая дата', $html);
        $this->assertStringContainsString('Смотреть курсы', $html);
    }

    /** @test */
    public function course_without_deposit_or_trial_amount_does_not_render_empty_pay(): void
    {
        MarketingSetting::create(['deposit_enabled' => true]);
        $course = Course::factory()->create([
            'slug' => 'empty-pay-course',
            'deposit_amount' => null,
            'trial_price' => null,
            'trial_schedule_id' => null,
        ]);
        Tariff::factory()->for($course)->create(['title' => 'Весь курс', 'price' => 6000]);

        $html = $this->get('/k/'.$course->slug)->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('/Оплатить\s*₽/u', $html);
        $this->assertDoesNotMatchRegularExpression('/Сумма\s*₽/u', $html);
        $this->assertStringNotContainsString('Забронируйте место за', $html);
        $this->assertStringNotContainsString('Купить пробное', $html);
    }

    /** @test */
    public function course_with_trial_amount_does_not_emit_empty_pay_in_static_html(): void
    {
        $course = Course::factory()->create([
            'slug' => 'priced-trial-course',
            'trial_price' => 1500,
        ]);
        Tariff::factory()->for($course)->create();
        $session = Schedule::create([
            'title' => 'Пробное',
            'course_id' => $course->id,
            'start' => Carbon::parse('2026-08-20 19:00:00'),
        ]);
        $course->update(['trial_schedule_id' => $session->id]);

        $html = $this->get('/k/'.$course->slug)->assertOk()->getContent();

        $this->assertStringContainsString('Купить пробное', $html);
        $this->assertStringContainsString('1 500 ₽', $html);
        $this->assertDoesNotMatchRegularExpression('/Оплатить\s*₽/u', $html);
        $this->assertDoesNotMatchRegularExpression('/Сумма\s*₽ будет зачтена/u', $html);
    }
}
