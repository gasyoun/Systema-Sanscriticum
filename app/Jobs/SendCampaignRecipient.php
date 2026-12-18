<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Listeners\Email\EnforceMailSendingGuards;
use App\Mail\CampaignMail;
use App\Models\CampaignRecipient;
use App\Models\SuppressedEmail;
use App\Services\Email\CampaignHtmlRenderer;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * H1449 B6 — one queued job per CampaignRecipient. Early-returns entirely
 * when `email_campaigns` is OFF.
 *
 * Доводка (27-10-2026), после кампании #4, где 894 из 895 писем
 * «отправились» за одну минуту при лимите 30/мин:
 *  - письмо уходит `sendNow()` прямо из этой задачи. Раньше `send()` на
 *    ShouldQueue-Mailable лишь ставил второе задание в очередь, и `sent_at`
 *    штамповался в момент ПОСТАНОВКИ, а глобальный guard затем молча
 *    отбрасывал всё сверх минутного лимита;
 *  - темп кампании — свой лимит `mail.campaign_per_minute` (меньше общего,
 *    запас под транзакционные письма). Сверх лимита задача не отбрасывается,
 *    а возвращается в очередь до следующей минуты;
 *  - `sent_at` — только когда SMTP принял письмо; отказ guard'а (null от
 *    sendNow) — повтор, подавленный/отписавшийся адрес — `failed_at`;
 *  - после каждого исхода кампания проверяет, не пора ли ей стать `sent`.
 */
final class SendCampaignRecipient implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const CAMPAIGN_THROTTLE_KEY = 'mail-campaign-throttle';

    /** SMTP-исключения: три попытки, дальше получатель уходит в failed_at. */
    public int $maxExceptions = 3;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public function __construct(
        public readonly int $campaignRecipientId,
    ) {
        $this->onQueue('mailing');
    }

    /**
     * Возвраты в очередь из-за темпа — штатная часть работы, а не сбой:
     * supervisor-long держит tries=1, поэтому границу задаёт время, а не
     * число попыток. Сутки с запасом покрывают и отложенный старт
     * (CampaignSender разносит задачи по минутам).
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(CampaignHtmlRenderer $renderer): void
    {
        if (! (bool) config('features.email_campaigns')) {
            return;
        }

        $recipient = CampaignRecipient::with(['campaign', 'user'])->find($this->campaignRecipientId);
        if ($recipient === null || $recipient->campaign === null) {
            Log::warning('SendCampaignRecipient: recipient or campaign not found.', [
                'campaign_recipient_id' => $this->campaignRecipientId,
            ]);

            return;
        }

        if (! $recipient->isPending()) {
            return;
        }

        $skipReason = $this->skipReason($recipient);
        if ($skipReason !== null) {
            $this->finish($recipient, $skipReason);

            return;
        }

        $wait = $this->secondsUntilBudget();
        if ($wait > 0) {
            $this->release($wait + random_int(0, 15));

            return;
        }

        RateLimiter::hit(self::CAMPAIGN_THROTTLE_KEY, 60);

        $bodyHtml = $renderer->render($recipient->campaign->body_html, $recipient);
        $sent = Mail::to($recipient->email)->sendNow(new CampaignMail($recipient->campaign->subject, $bodyHtml));

        if ($sent === null) {
            // Отказ глобального guard'а: адрес подавили между проверками
            // или общий минутный лимит выбрали транзакционные письма.
            $skipReason = $this->skipReason($recipient);
            if ($skipReason !== null) {
                $this->finish($recipient, $skipReason);

                return;
            }

            $this->release(60 + random_int(0, 15));

            return;
        }

        $recipient->updateQuietly(['sent_at' => now()]);
        $recipient->campaign->markSentIfComplete();
    }

    public function failed(?Throwable $exception): void
    {
        $recipient = CampaignRecipient::with('campaign')->find($this->campaignRecipientId);
        if ($recipient === null) {
            return;
        }

        $reason = $exception === null
            ? 'failed'
            : 'error: '.class_basename($exception).': '.$exception->getMessage();

        $this->finish($recipient, $reason);
    }

    /** Причина не слать вовсе — проверяется в момент отправки, не постановки. */
    private function skipReason(CampaignRecipient $recipient): ?string
    {
        if (SuppressedEmail::isSuppressed($recipient->email)) {
            return 'suppressed';
        }

        if ($recipient->user !== null && ! $recipient->user->wants_email_announcements) {
            return 'unsubscribed';
        }

        return null;
    }

    private function finish(CampaignRecipient $recipient, string $reason): void
    {
        $recipient->markFailed($reason);
        $recipient->campaign?->markSentIfComplete();
    }

    /** 0 — можно слать сейчас; иначе сколько секунд ждать свободного слота. */
    private function secondsUntilBudget(): int
    {
        $global = (int) config('mail.throttle_per_minute', 30);
        $campaign = (int) config('mail.campaign_per_minute', 20);
        if ($global > 0) {
            $campaign = $campaign > 0 ? min($campaign, $global) : $global;
        }

        $wait = 0;
        if ($campaign > 0 && RateLimiter::tooManyAttempts(self::CAMPAIGN_THROTTLE_KEY, $campaign)) {
            $wait = max($wait, RateLimiter::availableIn(self::CAMPAIGN_THROTTLE_KEY));
        }
        if ($global > 0 && RateLimiter::tooManyAttempts(EnforceMailSendingGuards::THROTTLE_KEY, $global)) {
            $wait = max($wait, RateLimiter::availableIn(EnforceMailSendingGuards::THROTTLE_KEY));
        }

        return $wait > 0 ? max(1, $wait) : 0;
    }
}
