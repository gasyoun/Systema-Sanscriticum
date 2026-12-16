<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessTelegramMagnetUpdate;
use App\Jobs\SendLeadMagnet;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\MarketingSetting;
use App\Services\Leads\WebinarInviteWelcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Заявка на предстоящий вебинар: при первой привязке чата бот сразу называет
 * дату и ссылку на эфир вместо молчания до окна магнита («за час до старта»).
 */
class WebinarInviteWelcomeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        MarketingSetting::create([
            'tg_bot_username' => 'samskrte_bot',
            'tg_bot_token' => 'fake-tg-token',
        ]);
        Carbon::setTestNow('2026-12-16 12:00:00');
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function landing(array $overrides = []): LandingPage
    {
        return LandingPage::create(array_merge([
            'title' => 'L',
            'slug' => 'l-'.uniqid(),
            'is_active' => true,
            'webinar_label' => 'Стрим-анонс весенних курсов',
            'webinar_url' => 'https://zoom.us/j/1?pwd=abc',
            'webinar_date' => '2027-01-16 19:00:00',
            'magnet_lead_minutes' => 60,
            'lead_magnet_enabled' => true,
            'lead_magnet_file_path' => 'magnets/file.pdf',
        ], $overrides));
    }

    private function unboundLead(LandingPage $landing, array $overrides = []): Lead
    {
        return Lead::create(array_merge([
            'name' => 'Иван',
            'contact' => '+70000000000',
            'landing_page_id' => $landing->id,
            'magnet_token' => Str::random(16),
            'magnet_channel' => 'telegram',
            'telegram_chat_id' => null,
        ], $overrides));
    }

    private function start(Lead $lead, int $chatId = 777888999): void
    {
        (new ProcessTelegramMagnetUpdate([
            'message' => ['chat' => ['id' => $chatId], 'text' => '/start '.$lead->magnet_token],
        ]))->handle();
    }

    /** @test */
    public function first_start_replies_with_date_and_link(): void
    {
        Bus::fake([SendLeadMagnet::class]);
        $lead = $this->unboundLead($this->landing());

        $this->start($lead);

        $this->assertSame(777888999, (int) $lead->fresh()->telegram_chat_id);
        Http::assertSent(fn ($req) => str_contains($req->url(), '/sendMessage')
            && (int) $req['chat_id'] === 777888999
            && str_contains((string) $req['text'], 'Вы записаны на «Стрим-анонс весенних курсов»')
            && str_contains((string) $req['text'], 'суббота, 16 января 2027, 19:00 МСК')
            && str_contains((string) $req['text'], 'https://zoom.us/j/1?pwd=abc'));
    }

    /** @test */
    public function second_start_does_not_repeat_the_link(): void
    {
        $lead = $this->unboundLead($this->landing(), ['telegram_chat_id' => 111]);

        $this->start($lead, 111);

        Http::assertNothingSent();
    }

    /** @test */
    public function nothing_sent_while_magnet_window_is_open(): void
    {
        // Окно магнита открыто (18:00–21:00): ссылку везёт сам магнит с подписью.
        Carbon::setTestNow('2027-01-16 18:30:00');
        Bus::fake([SendLeadMagnet::class]);
        $lead = $this->unboundLead($this->landing());

        $this->start($lead);

        Http::assertNothingSent();
        Bus::assertDispatched(SendLeadMagnet::class);
    }

    /** @test */
    public function welcome_is_sent_inside_window_when_landing_has_no_magnet(): void
    {
        // Магнита нет — ссылке больше ехать не на чём, приветствие не снимаем.
        Carbon::setTestNow('2027-01-16 18:30:00');
        $lead = $this->unboundLead($this->landing([
            'lead_magnet_enabled' => false,
            'lead_magnet_file_path' => null,
        ]));

        $this->start($lead);

        Http::assertSent(fn ($req) => str_contains((string) $req['text'], 'https://zoom.us/j/1?pwd=abc'));
    }

    /** @test */
    public function nothing_sent_after_webinar_is_over(): void
    {
        // Окно закрылось в 21:00 (старт + грейс) — приглашать уже некуда.
        Carbon::setTestNow('2027-01-16 21:30:00');
        $lead = $this->unboundLead($this->landing());

        $this->start($lead);

        $this->assertSame(777888999, (int) $lead->fresh()->telegram_chat_id);
        Http::assertNothingSent();
    }

    /** @test */
    public function nothing_sent_without_webinar_link(): void
    {
        $lead = $this->unboundLead($this->landing(['webinar_url' => null]));

        $this->start($lead);

        Http::assertNothingSent();
    }

    /** @test */
    public function text_escapes_label_and_link_for_html_parse_mode(): void
    {
        $landing = $this->landing([
            'webinar_label' => 'Вебинар <b>жирный</b> & Co',
            'webinar_url' => 'https://zoom.us/j/2?pwd=a&foo=1',
        ]);

        $text = WebinarInviteWelcome::text($landing);

        $this->assertStringContainsString('Вы записаны на «Вебинар &lt;b&gt;жирный&lt;/b&gt; &amp; Co».', $text);
        $this->assertStringContainsString('href="https://zoom.us/j/2?pwd=a&amp;foo=1"', $text);
        $this->assertStringNotContainsString('<b>жирный</b>', $text);
        $this->assertStringContainsString('Сохраните это сообщение — ссылка будет действовать в день вебинара.', $text);
    }
}
