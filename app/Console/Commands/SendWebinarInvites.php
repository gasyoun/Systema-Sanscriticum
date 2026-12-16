<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\LandingPage;
use App\Models\Lead;
use App\Services\Leads\LeadStepMailer;
use Illuminate\Console\Command;

/**
 * Рассылает лидам письмо-приглашение со ссылкой на предстоящий вебинар.
 *
 * До 16-12-2026 триггером служил шаг бота в n8n (POST /api/webhooks/lead-step);
 * воркфлоу «Webinar Bot» архивированы 08-10, и два вебинара подряд приглашения
 * рассылали вручную. Теперь письмо уходит само, в пределах одного прохода
 * планировщика (5 минут), любому лиду с email — откуда бы заявка ни пришла.
 *
 * Отбор: лендинг с заполненной ссылкой и вебинаром в будущем (плюс грейс после
 * старта — опоздавшим), лиды без отправленного webinar_invite. Прошлые вебинары
 * не трогаем — ретроспективной рассылки нет. Идемпотентность — за LeadStepMailer
 * (LeadStepEmail UNIQUE(lead_id, step)). Запуск каждые 5 минут
 * (SchedulesPresenceAndMarathon).
 */
final class SendWebinarInvites extends Command
{
    protected $signature = 'webinar:send-invites
        {--dry-run : только показать, кому уйдёт письмо, ничего не отправляя}
        {--landing=* : id лендингов; по умолчанию — все предстоящие вебинары}';

    protected $description = 'Разослать лидам письмо-приглашение со ссылкой на предстоящий вебинар';

    public function handle(LeadStepMailer $mailer): int
    {
        $landings = LandingPage::query()
            ->whereNotNull('webinar_url')
            ->where('webinar_url', '!=', '')
            ->whereNotNull('webinar_date')
            // Опоздавшим тоже шлём: то же окно, что у выдачи магнита,
            // [старт − offset; старт + грейс].
            ->where('webinar_date', '>=', now()->subMinutes(LandingPage::MAGNET_GRACE_AFTER_START_MINUTES))
            ->when($this->option('landing') !== [], fn ($query) => $query->whereIn('id', $this->option('landing')))
            ->orderBy('id')
            ->get();

        $sent = 0;
        $pending = 0;
        $dryRun = (bool) $this->option('dry-run');

        foreach ($landings as $landing) {
            Lead::query()
                ->where('landing_page_id', $landing->id)
                ->whereNotNull('email')
                ->where('email', '!=', '')
                ->whereDoesntHave('stepEmails', fn ($query) => $query->where('step', 'webinar_invite'))
                ->orderBy('id')
                ->chunkById(200, function ($leads) use ($mailer, $dryRun, &$sent, &$pending): void {
                    foreach ($leads as $lead) {
                        if ($dryRun) {
                            $pending++;
                            $this->line('  lead #'.$lead->id.' → '.$this->maskEmail((string) $lead->email)
                                .' (заявка '.$lead->created_at?->format('d.m.Y H:i').')');

                            continue;
                        }

                        if ($mailer->deliver($lead, 'webinar_invite') === 'sent') {
                            $sent++;
                        }
                    }
                });
        }

        $landingsCount = $landings->count();

        if ($dryRun) {
            $this->info("Webinar invites: dry-run, {$pending} letter(s) would be sent ({$landingsCount} landing(s)).");

            return self::SUCCESS;
        }

        $this->info("Webinar invites: sent {$sent} email(s) ({$landingsCount} landing(s)).");

        return self::SUCCESS;
    }

    /** В dry-run адрес не печатаем целиком: оператору хватает начала локальной части. */
    private function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 2).'***@'.$domain;
    }
}
