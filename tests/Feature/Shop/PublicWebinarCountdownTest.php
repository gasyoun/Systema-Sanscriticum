<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicWebinarCountdownTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('countdownStates')]
    public function test_the_built_webinar_page_uses_the_moscow_date_and_hides_the_countdown_at_start(
        string $now,
        ?string $start,
        bool $showCountdown,
        ?string $expectedText,
    ): void {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $this->travelTo(Carbon::parse($now));

        $page = LandingPage::create([
            'title' => 'Открытый вебинар по грамматике',
            'slug' => 'audit-webinar-countdown',
            'is_active' => true,
            'webinar_date' => $start,
            'content' => [[
                'type' => 'new_hero_with_form',
                'data' => ['title' => 'Синтетический вебинар', 'show_days_countdown' => $showCountdown],
            ]],
        ]);

        $res = $this->get(route('promo.show', $page->slug))
            ->assertOk()->assertViewIs('promo.show')->assertSee('Синтетический вебинар');

        $badge = (new Crawler($res->getContent()))
            ->filterXPath('//span[starts-with(normalize-space(.),"Осталось ") or starts-with(normalize-space(.),"Эфир ")]');

        $this->assertCount($expectedText === null ? 0 : 1, $badge);
        if ($expectedText !== null) {
            $this->assertSame($expectedText, $badge->text());
        }
    }

    public static function countdownStates(): iterable
    {
        yield 'five minutes before the start' => ['2031-02-01 15:55:00 UTC', '2031-02-01 19:00:00', true, 'Эфир сегодня'];
        yield 'still yesterday in UTC' => ['2031-01-31 21:05:00 UTC', '2031-02-01 00:15:00', true, 'Эфир сегодня'];
        yield 'tomorrow in Moscow across midnight' => ['2031-01-31 20:45:00 UTC', '2031-02-01 00:15:00', true, 'Эфир завтра'];
        yield 'tomorrow even when more than 24 hours remain' => ['2031-01-31 05:00:00 UTC', '2031-02-01 19:00:00', true, 'Эфир завтра'];
        yield 'farther away keeps the existing day count' => ['2031-01-30 05:00:00 UTC', '2031-02-01 19:00:00', true, 'Осталось 3 дня'];
        yield 'at the start' => ['2031-02-01 16:00:00 UTC', '2031-02-01 19:00:00', true, null];
        yield 'after the start' => ['2031-02-01 18:00:00 UTC', '2031-02-01 19:00:00', true, null];
        yield 'date not configured' => ['2031-02-01 10:15:00 UTC', null, true, null];
        yield 'countdown disabled' => ['2031-02-01 10:15:00 UTC', '2031-02-01 19:00:00', false, null];
    }
}
