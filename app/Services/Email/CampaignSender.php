<?php

declare(strict_types=1);

namespace App\Services\Email;

use App\Jobs\SendCampaignRecipient;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\SuppressedEmail;
use App\Services\Cabinet\RecoveryStateResolver;
use Illuminate\Support\Str;

/**
 * H1449 B6/B7 — resolves a Campaign's segment into CampaignRecipient rows and
 * dispatches one queued job per recipient; also builds the "догон"
 * (resend-to-non-openers) campaign. Early-returns entirely when
 * `email_campaigns` is OFF — the prod-inert guarantee.
 *
 * Задачи разносятся по минутам (`mail.campaign_per_minute` на минуту), чтобы
 * очередь не будила сотни задач разом ради двадцати слотов; точный темп всё
 * равно держит сама задача.
 */
class CampaignSender
{
    public function __construct(
        private readonly CampaignSegmentResolver $segmentResolver,
    ) {}

    /** Creates one CampaignRecipient per resolved, non-suppressed segment member and queues the send. */
    public function send(Campaign $campaign): void
    {
        if (! (bool) config('features.email_campaigns')) {
            return;
        }

        $users = $this->segmentResolver->resolve($campaign->segment);
        $already = $campaign->recipients()
            ->pluck('email')
            ->map(fn ($email) => mb_strtolower((string) $email))
            ->all();
        $isLifecycle = ($campaign->segment['type'] ?? null) === 'lifecycle';
        $recovery = $isLifecycle ? app(RecoveryStateResolver::class) : null;

        $campaign->update(['status' => Campaign::STATUS_SENDING]);

        $created = [];
        foreach ($users as $user) {
            $email = mb_strtolower((string) $user->email);
            if ($email === '' || SuppressedEmail::isSuppressed($email)) {
                continue;
            }
            if (in_array($email, $already, true)) {
                continue;
            }
            if ($recovery !== null && $recovery->resolve($user)->suppressOffers()) {
                continue;
            }

            $recipient = $campaign->recipients()->create([
                'user_id' => $user->id,
                'email' => $email,
                'pixel_token' => (string) Str::uuid(),
            ]);
            $already[] = $email;
            $created[] = $recipient;
        }

        // Сначала все строки, потом задачи: быстрый воркер не должен увидеть
        // «очередь пуста» и закрыть кампанию, пока список ещё строится.
        $this->dispatchAll($created);

        // Пустой сегмент (или все уже получили) — кампания не висит в `sending`.
        $campaign->markSentIfComplete();
    }

    /**
     * "Догнать неоткрывших" (Anton's догон): a new Campaign reusing the
     * source's subject/body, targeting only recipients of the source
     * campaign whose `opened_at` is still null. Each new recipient links
     * back via `resend_of_id`.
     *
     * Берём только тех, кому письмо действительно ушло (`sent_at`), и
     * заново проверяем согласие: отписавшийся после первой волны догона
     * не получает.
     */
    public function resend(Campaign $source): Campaign
    {
        $resend = Campaign::query()->create([
            'subject' => $source->subject,
            'body_html' => $source->body_html,
            'segment' => $source->segment,
            'status' => Campaign::STATUS_DRAFT,
        ]);

        if (! (bool) config('features.email_campaigns')) {
            return $resend;
        }

        $nonOpeners = $source->recipients()
            ->with('user')
            ->whereNotNull('sent_at')
            ->whereNull('opened_at')
            ->whereNull('clicked_at')
            ->get();

        $resend->update(['status' => Campaign::STATUS_SENDING]);

        $created = [];
        foreach ($nonOpeners as $original) {
            if (SuppressedEmail::isSuppressed($original->email)) {
                continue;
            }
            if ($original->user !== null && ! $original->user->wants_email_announcements) {
                continue;
            }

            $created[] = $resend->recipients()->create([
                'user_id' => $original->user_id,
                'email' => $original->email,
                'pixel_token' => (string) Str::uuid(),
                'resend_of_id' => $original->id,
            ]);
        }

        $this->dispatchAll($created);

        $resend->markSentIfComplete();

        return $resend;
    }

    /** @param  list<CampaignRecipient>  $recipients */
    private function dispatchAll(array $recipients): void
    {
        $perMinute = max(1, (int) config('mail.campaign_per_minute', 20));

        foreach ($recipients as $position => $recipient) {
            $delayMinutes = intdiv($position, $perMinute);

            $pending = SendCampaignRecipient::dispatch($recipient->id);
            if ($delayMinutes > 0) {
                $pending->delay(now()->addMinutes($delayMinutes));
            }
        }
    }
}
