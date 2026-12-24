<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\Unsubscribable;
use App\Models\LandingPage;
use App\Models\Lead;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Приветственное письмо лиду со ссылкой на вебинар.
 * Уходит лидам с email, пока вебинар не начался: планировщик webinar:send-invites
 * (с 16-12-2026; раньше — шаг бота в n8n через /api/webhooks/lead-step).
 * Дата/название берутся из landing_pages.
 */
class LeadWebinarInviteMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;
    use Unsubscribable;

    /**
     * SMTP отвечает транзиентными сбоями (455 «Try again later», пустый ответ
     * вместо 250), а Horizon на очереди mailing даёт одну попытку: сбой = письмо
     * потеряно. SendQueuedMailable переносит tries/backoff в задачу, и они
     * перекрывают настройку воркера. Других повторов нет: строка lead_step_emails
     * ставится до отправки (LeadStepMailer).
     */
    public int $tries = 4;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 900];

    public function __construct(
        public Lead $lead,
        public LandingPage $landing,
    ) {
        $this->onQueue('mailing');
    }

    public function envelope(): Envelope
    {
        $label = $this->landing->webinar_label ?: 'вебинар';

        return new Envelope(
            subject: "Вы записаны на {$label} — ссылка для подключения",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.lead.webinar-invite',
        );
    }

    /**
     * Все попытки исчерпаны: письмо не ушло, а строка «отправлено» уже стоит —
     * повторно команда это приглашение не возьмёт. Оставляем след с лидом,
     * чтобы дослать руками.
     */
    public function failed(Throwable $e): void
    {
        Log::error('LeadWebinarInviteMail: приглашение не доставлено после всех попыток', [
            'lead_id' => $this->lead->id,
            'landing_id' => $this->landing->id,
            'email' => $this->lead->email,
            'error' => $e->getMessage(),
        ]);
    }
}
