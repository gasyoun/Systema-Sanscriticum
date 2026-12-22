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

class PublicWebinarStartTimeTest extends TestCase
{
    use RefreshDatabase;

    private function webinarBadge(?string $date): Crawler
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $this->travelTo(Carbon::parse('2031-01-30 19:00', 'Europe/Moscow'));

        $landing = LandingPage::create([
            'title' => 'Открытый вебинар по грамматике',
            'slug' => 'public-webinar-start-fixture',
            'is_active' => true,
            'webinar_label' => 'Бесплатный вебинар',
            'webinar_date' => $date,
            'content' => [],
        ]);

        $res = $this->get(route('promo.show', $landing->slug))->assertOk()->assertViewIs('promo.legacy');

        return (new Crawler($res->getContent()))
            ->filterXPath('//p[normalize-space(.)="Бесплатный вебинар"]/parent::div');
    }

    public function test_a_standalone_webinar_page_shows_its_start_time_and_time_zone(): void
    {
        $badge = $this->webinarBadge('2031-02-01 00:15:00');
        $this->assertCount(1, $badge);
        $this->assertMatchesRegularExpression('/01\s+фев/u', $badge->text());
        $this->assertStringContainsString('00:15 МСК', $badge->text());
        $this->assertSame('2031-02-01T00:15:00+03:00', $badge->filter('time')->attr('datetime'));
    }

    public function test_a_legacy_date_without_a_time_does_not_show_a_midnight_start(): void
    {
        $badge = $this->webinarBadge('2031-02-01');
        $this->assertCount(1, $badge);
        $this->assertMatchesRegularExpression('/01\s+фев/u', $badge->text());
        $this->assertStringNotContainsString('00:00', $badge->text());
        $this->assertSame('2031-02-01', $badge->filter('time')->attr('datetime'));
    }

    public static function noUpcomingDate(): array
    {
        return [
            'unknown date' => [null],
            'past date' => ['2031-01-29 12:30:00'],
        ];
    }

    #[DataProvider('noUpcomingDate')]
    public function test_unknown_and_past_webinars_do_not_get_an_upcoming_start_badge(?string $date): void
    {
        $this->assertCount(0, $this->webinarBadge($date));
    }
}
