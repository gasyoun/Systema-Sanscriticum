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

class StorefrontWebinarDateTest extends TestCase
{
    use RefreshDatabase;

    public static function events(): array
    {
        return [
            'date comes from title' => [['title' => 'Открытый вебинар · 2 февраля 2031, 00:15 МСК'], '02 февраля 2031'],
            'date comes from label' => [['webinar_label' => '2 февраля 2031, 00:15 МСК'], '02 февраля 2031'],
            'stored start takes precedence' => [[
                'webinar_date' => '2031-02-05 12:00:00',
                'webinar_label' => '2 февраля 2031, 00:15 МСК',
            ], '05 февраля 2031'],
            'undated' => [['webinar_label' => 'Дата уточняется'], null],
            'already passed' => [['webinar_label' => '1 февраля 2031, 00:15 МСК'], null],
        ];
    }

    #[DataProvider('events')]
    public function test_a_webinar_card_shows_only_its_known_future_start_day(array $fields, ?string $expectedDay): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $this->travelTo(Carbon::parse('2031-02-01 19:00', 'Europe/Moscow'));

        $index = LandingPage::create([
            'title' => 'Расписание открытых вебинаров',
            'slug' => 'audit-events',
            'is_active' => true,
            'is_listed' => false,
            'content' => [[
                'type' => 'courses_grid',
                'data' => ['title' => 'Ближайшие вебинары', 'limit' => 6],
            ]],
        ]);
        $event = LandingPage::create($fields + [
            'title' => 'Открытый вебинар',
            'slug' => 'audit-dated-webinar',
            'is_active' => true,
            'is_listed' => true,
            'webinar_date' => null,
        ]);

        $page = $this->get(route('promo.show', $index->slug))->assertOk();
        $card = (new Crawler($page->getContent()))->filter('a[href="'.route('promo.show', $event->slug).'"]');
        $this->assertCount(1, $card);
        $date = $card->filterXPath('.//div[i[contains(@class, "fa-calendar-alt")]]');

        if ($expectedDay === null) {
            $this->assertCount(0, $date);

            return;
        }

        $this->assertCount(1, $date);
        $this->assertSame('Старт: '.$expectedDay, $date->text());
    }
}
