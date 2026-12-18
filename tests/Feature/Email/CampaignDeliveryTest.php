<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Jobs\SendCampaignRecipient;
use App\Listeners\Email\EnforceMailSendingGuards;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Lead;
use App\Models\SuppressedEmail;
use App\Models\User;
use App\Services\Email\CampaignSegmentResolver;
use App\Services\Email\CampaignSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Tests\TestCase;

/**
 * Доводка email-кампаний (27-10-2026): кампания #4 пометила 894 письма
 * отправленными за минуту при лимите 30/мин — `sent_at` ставился при
 * постановке письма в очередь, а guard молча отбрасывал всё сверх лимита.
 * Здесь — через реальный array-транспорт (не Mail::fake: тот не зовёт
 * MessageSending, guard не участвовал бы): `sent_at` ⇔ письмо дошло до
 * транспорта; сверх темпа задача ждёт, а не теряет письмо; кампания сама
 * закрывается в `sent`.
 */
class CampaignDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private ArrayTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'features.email_campaigns' => true,
            'mail.throttle_per_minute' => 30,
            'mail.campaign_per_minute' => 20,
        ]);
        RateLimiter::clear(EnforceMailSendingGuards::THROTTLE_KEY);
        RateLimiter::clear(SendCampaignRecipient::CAMPAIGN_THROTTLE_KEY);

        /** @var ArrayTransport $transport */
        $transport = app('mailer')->getSymfonyTransport();
        $transport->flush();
        $this->transport = $transport;
    }

    private function campaign(array $segment = ['type' => 'all_subscribers']): Campaign
    {
        return Campaign::query()->create([
            'subject' => 'Subject',
            'body_html' => '<p>Body <a href="https://example.com">link</a></p>',
            'segment' => $segment,
        ]);
    }

    public function test_sent_at_is_stamped_only_when_the_message_reaches_the_transport_and_campaign_closes(): void
    {
        User::factory()->count(3)->create(['wants_email_announcements' => true]);
        $campaign = $this->campaign();

        app(CampaignSender::class)->send($campaign);

        $this->assertCount(3, $this->transport->messages());
        $this->assertSame(3, $campaign->deliveredCount());
        $campaign->refresh();
        $this->assertSame(Campaign::STATUS_SENT, $campaign->status);
        $this->assertNotNull($campaign->sent_at);
    }

    public function test_over_campaign_pace_the_recipient_waits_instead_of_being_marked_sent(): void
    {
        config(['mail.campaign_per_minute' => 2]);
        User::factory()->count(3)->create(['wants_email_announcements' => true]);
        $campaign = $this->campaign();

        app(CampaignSender::class)->send($campaign);

        $this->assertCount(2, $this->transport->messages());
        $this->assertSame(2, $campaign->deliveredCount());
        $this->assertSame(1, $campaign->pendingCount());
        $this->assertSame(0, $campaign->failedCount());
        $this->assertSame(Campaign::STATUS_SENDING, $campaign->refresh()->status);
    }

    public function test_exhausted_global_budget_leaves_room_for_nothing_and_recipient_stays_pending(): void
    {
        for ($i = 0; $i < 30; $i++) {
            RateLimiter::hit(EnforceMailSendingGuards::THROTTLE_KEY, 60);
        }
        User::factory()->create(['wants_email_announcements' => true]);
        $campaign = $this->campaign();

        app(CampaignSender::class)->send($campaign);

        $this->assertCount(0, $this->transport->messages());
        $recipient = $campaign->recipients()->sole();
        $this->assertNull($recipient->sent_at);
        $this->assertNull($recipient->failed_at);
    }

    public function test_campaign_pace_is_capped_by_the_global_throttle(): void
    {
        config(['mail.throttle_per_minute' => 2, 'mail.campaign_per_minute' => 50]);
        User::factory()->count(3)->create(['wants_email_announcements' => true]);
        $campaign = $this->campaign();

        app(CampaignSender::class)->send($campaign);

        $this->assertCount(2, $this->transport->messages());
        $this->assertSame(1, $campaign->pendingCount());
    }

    public function test_recipient_who_unsubscribed_after_queueing_is_not_sent_and_is_marked_failed(): void
    {
        $user = User::factory()->create(['wants_email_announcements' => true]);
        $campaign = $this->campaign();
        $campaign->update(['status' => Campaign::STATUS_SENDING]);
        $recipient = $campaign->recipients()->create(['user_id' => $user->id, 'email' => $user->email]);

        $user->update(['wants_email_announcements' => false]);
        SendCampaignRecipient::dispatchSync($recipient->id);

        $this->assertCount(0, $this->transport->messages());
        $recipient->refresh();
        $this->assertNull($recipient->sent_at);
        $this->assertSame('unsubscribed', $recipient->failure_reason);
        $this->assertSame(Campaign::STATUS_SENT, $campaign->refresh()->status);
    }

    public function test_address_suppressed_after_queueing_is_marked_failed(): void
    {
        $campaign = $this->campaign();
        $campaign->update(['status' => Campaign::STATUS_SENDING]);
        $recipient = $campaign->recipients()->create(['email' => 'late-bounce@example.com']);

        SuppressedEmail::suppress('late-bounce@example.com', 'hard_bounce');
        SendCampaignRecipient::dispatchSync($recipient->id);

        $this->assertCount(0, $this->transport->messages());
        $this->assertSame('suppressed', $recipient->refresh()->failure_reason);
    }

    public function test_failed_hook_records_the_error_and_closes_the_campaign(): void
    {
        $campaign = $this->campaign();
        $campaign->update(['status' => Campaign::STATUS_SENDING]);
        $recipient = $campaign->recipients()->create(['email' => 'smtp-broken@example.com']);

        (new SendCampaignRecipient($recipient->id))->failed(new RuntimeException('550 mailbox unavailable'));

        $recipient->refresh();
        $this->assertNotNull($recipient->failed_at);
        $this->assertStringContainsString('550 mailbox unavailable', (string) $recipient->failure_reason);
        $this->assertSame(Campaign::STATUS_SENT, $campaign->refresh()->status);
    }

    public function test_already_sent_recipient_is_not_sent_twice(): void
    {
        $campaign = $this->campaign();
        $recipient = $campaign->recipients()->create(['email' => 'once@example.com', 'sent_at' => now()]);

        SendCampaignRecipient::dispatchSync($recipient->id);

        $this->assertCount(0, $this->transport->messages());
    }

    public function test_empty_segment_does_not_leave_the_campaign_hanging_in_sending(): void
    {
        $campaign = $this->campaign();

        app(CampaignSender::class)->send($campaign);

        $this->assertSame(Campaign::STATUS_SENT, $campaign->refresh()->status);
        $this->assertSame(0, $campaign->recipients()->count());
    }

    public function test_jobs_are_spread_over_minutes_by_campaign_pace(): void
    {
        Queue::fake();
        config(['mail.campaign_per_minute' => 20]);
        User::factory()->count(45)->create(['wants_email_announcements' => true]);

        app(CampaignSender::class)->send($this->campaign());

        $delays = [];
        Queue::assertPushed(SendCampaignRecipient::class, function (SendCampaignRecipient $job) use (&$delays): bool {
            $delays[] = $job->delay === null ? 0 : (int) round(now()->diffInMinutes($job->delay, true));

            return true;
        });
        sort($delays);
        $this->assertSame(array_merge(array_fill(0, 20, 0), array_fill(0, 20, 1), array_fill(0, 5, 2)), $delays);
    }

    public function test_resend_targets_only_delivered_non_openers_with_consent(): void
    {
        Queue::fake();
        $delivered = User::factory()->create(['wants_email_announcements' => true]);
        $neverSent = User::factory()->create(['wants_email_announcements' => true]);
        $unsubscribed = User::factory()->create(['wants_email_announcements' => false]);
        $clicked = User::factory()->create(['wants_email_announcements' => true]);

        $campaign = $this->campaign();
        $deliveredRow = $campaign->recipients()->create(['user_id' => $delivered->id, 'email' => $delivered->email, 'sent_at' => now()]);
        $campaign->recipients()->create(['user_id' => $neverSent->id, 'email' => $neverSent->email, 'failed_at' => now(), 'failure_reason' => 'error']);
        $campaign->recipients()->create(['user_id' => $unsubscribed->id, 'email' => $unsubscribed->email, 'sent_at' => now()]);
        $campaign->recipients()->create(['user_id' => $clicked->id, 'email' => $clicked->email, 'sent_at' => now(), 'clicked_at' => now()]);

        $resend = app(CampaignSender::class)->resend($campaign);

        $this->assertSame([$deliveredRow->id], $resend->recipients()->pluck('resend_of_id')->all());
        Queue::assertPushed(SendCampaignRecipient::class, 1);
    }

    public function test_lead_stage_segment_respects_email_consent(): void
    {
        $consenting = User::factory()->create(['wants_email_announcements' => true, 'email' => 'yes@example.com']);
        User::factory()->create(['wants_email_announcements' => false, 'email' => 'no@example.com']);
        Lead::factory()->create(['email' => 'yes@example.com', 'status' => 'warm']);
        Lead::factory()->create(['email' => 'no@example.com', 'status' => 'warm']);

        $users = app(CampaignSegmentResolver::class)->resolve(['type' => 'lead_stage', 'stage' => 'warm']);

        $this->assertSame([$consenting->id], $users->pluck('id')->all());
    }

    public function test_recipient_model_keeps_failed_state_terminal(): void
    {
        $campaign = $this->campaign();
        $recipient = $campaign->recipients()->create(['email' => 'x@example.com', 'sent_at' => now()]);

        $recipient->markFailed('late');

        $this->assertNull($recipient->refresh()->failed_at);
        $this->assertFalse(CampaignRecipient::query()->find($recipient->id)->isPending());
    }
}
