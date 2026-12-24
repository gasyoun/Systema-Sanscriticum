<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\LeadWebinarInviteMail;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Services\Leads\LeadStepMailer;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Письмо-приглашение со ссылкой на вебинар уходит из Laravel, без n8n:
 * мейлер (шаг webinar_invite, идемпотентность), команда-планировщик с отбором
 * по времени вебинара и повторные попытки в самой задаче очереди.
 */
class WebinarInviteDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-16 12:00:00');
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
            'webinar_label' => 'Бесплатный вебинар',
            'webinar_url' => 'https://zoom.us/j/1',
            'webinar_date' => now()->addWeek(),
        ], $overrides));
    }

    private function lead(LandingPage $landing, array $overrides = []): Lead
    {
        return Lead::create(array_merge([
            'name' => 'Иван',
            'contact' => '+70000000000',
            'email' => 'lead'.uniqid().'@example.com',
            'landing_page_id' => $landing->id,
        ], $overrides));
    }

    /** @test */
    public function mailer_sends_invite_and_is_idempotent(): void
    {
        Mail::fake();
        $lead = $this->lead($this->landing());
        $mailer = app(LeadStepMailer::class);

        $this->assertSame('sent', $mailer->deliver($lead, 'webinar_invite'));
        $this->assertDatabaseHas('lead_step_emails', ['lead_id' => $lead->id, 'step' => 'webinar_invite']);
        Mail::assertQueued(LeadWebinarInviteMail::class, 1);

        // Второй вход (вебхук n8n, повторный проход планировщика) письма не дублирует.
        $this->assertSame('already_sent', $mailer->deliver($lead, 'webinar_invite'));
        Mail::assertQueued(LeadWebinarInviteMail::class, 1);
    }

    /** @test */
    public function command_delivers_to_leads_with_email_only_once(): void
    {
        Mail::fake();
        $landing = $this->landing();
        $this->lead($landing);
        $this->lead($landing);
        $this->lead($landing, ['email' => null]); // без email письмо некуда — пропускаем

        $this->artisan('webinar:send-invites')->assertSuccessful();
        Mail::assertQueued(LeadWebinarInviteMail::class, 2);

        // Повторный прогон — новых писем нет.
        $this->artisan('webinar:send-invites')->assertSuccessful();
        Mail::assertQueued(LeadWebinarInviteMail::class, 2);
    }

    /** @test */
    public function command_skips_past_webinars_and_landings_without_link(): void
    {
        Mail::fake();
        // Вебинар давно прошёл — ретроспективной рассылки нет.
        $this->lead($this->landing(['webinar_date' => now()->subHours(3)]));
        // Ссылки на эфир нет — письмо собрать не из чего.
        $this->lead($this->landing(['webinar_url' => null]));
        // Даты вебинара нет.
        $this->lead($this->landing(['webinar_date' => null]));

        $this->artisan('webinar:send-invites')->assertSuccessful();
        Mail::assertNothingQueued();
        $this->assertDatabaseCount('lead_step_emails', 0);
    }

    /** @test */
    public function command_still_invites_late_signups_inside_grace_window(): void
    {
        Mail::fake();
        // Старт 30 минут назад, грейс +2 часа: опоздавшему ссылка ещё нужна.
        $this->lead($this->landing(['webinar_date' => now()->subMinutes(30)]));

        $this->artisan('webinar:send-invites')->assertSuccessful();
        Mail::assertQueued(LeadWebinarInviteMail::class, 1);
    }

    /** @test */
    public function dry_run_lists_recipients_and_sends_nothing(): void
    {
        Mail::fake();
        $lead = $this->lead($this->landing());

        $this->artisan('webinar:send-invites', ['--dry-run' => true])
            ->expectsOutputToContain('lead #'.$lead->id)
            ->expectsOutputToContain('le***@example.com') // адрес в выводе маскируется
            ->expectsOutputToContain('dry-run, 1 letter(s) would be sent')
            ->assertSuccessful();

        Mail::assertNothingQueued();
        $this->assertDatabaseCount('lead_step_emails', 0);
    }

    /** @test */
    public function landing_option_limits_the_run(): void
    {
        Mail::fake();
        $target = $this->landing();
        $other = $this->landing();
        $this->lead($target);
        $this->lead($other);

        $this->artisan('webinar:send-invites', ['--landing' => [$target->id]])->assertSuccessful();

        Mail::assertQueued(LeadWebinarInviteMail::class, 1);
        $this->assertDatabaseHas('lead_step_emails', ['lead_id' => Lead::where('landing_page_id', $target->id)->value('id'), 'step' => 'webinar_invite']);
        $this->assertDatabaseMissing('lead_step_emails', ['lead_id' => Lead::where('landing_page_id', $other->id)->value('id')]);
    }

    /** @test */
    public function queued_invite_job_carries_its_own_retries_and_backoff(): void
    {
        // Без Mail::fake: проверяем настоящую задачу, которая попадает в очередь.
        // Horizon на mailing даёт одну попытку — задача должна принести свои.
        Queue::fake();
        $landing = $this->landing(['webinar_date' => '2027-01-16 19:00:00']);
        $lead = $this->lead($landing);

        $this->assertSame('sent', app(LeadStepMailer::class)->deliver($lead, 'webinar_invite'));

        Queue::assertPushed(SendQueuedMailable::class, function (SendQueuedMailable $job): bool {
            return $job->tries === 4
                && $job->backoff() === [60, 300, 900]
                && $job->queue === 'mailing';
        });

        // Что реально уйдёт в тело задачи и что прочитает воркер (--tries=1 у
        // Horizon применяется только если задача не принесла своё).
        $queued = new SendQueuedMailable(new LeadWebinarInviteMail($lead, $landing));

        $this->assertSame(4, (new SyncQueue)->getJobTries($queued));
        $this->assertSame('60,300,900', (new SyncQueue)->getJobBackoff($queued));
    }

    /** @test */
    public function failure_after_last_attempt_is_logged_with_the_lead(): void
    {
        Log::spy();
        $landing = $this->landing();
        $lead = $this->lead($landing);

        (new LeadWebinarInviteMail($lead, $landing))
            ->failed(new \RuntimeException('Expected response code 250 but got empty code.'));

        // Строка «отправлено» уже стоит: повторов не будет — след должен указывать на лида.
        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $message, array $context) => str_contains($message, 'приглашение не доставлено')
                && $context['lead_id'] === $lead->id
                && $context['landing_id'] === $landing->id
                && str_contains($context['error'], '250')
        );
    }

    /** @test */
    public function command_is_scheduled_every_five_minutes(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'webinar:send-invites'));

        $this->assertCount(1, $events, 'webinar:send-invites не найден в расписании Kernel');
        $this->assertSame('*/5 * * * *', $events->first()->expression);
        $this->assertSame('send-webinar-invites', $events->first()->description);
    }

    /** @test */
    public function invite_letter_names_the_webinar_and_the_date_in_russian(): void
    {
        $landing = $this->landing([
            'webinar_label' => 'Стрим-анонс весенних курсов',
            'webinar_date' => '2027-01-16 19:00:00',
        ]);
        $lead = $this->lead($landing);
        $mail = new LeadWebinarInviteMail($lead, $landing);

        $this->assertSame('Вы записаны на Стрим-анонс весенних курсов — ссылка для подключения', $mail->envelope()->subject);

        $html = $mail->render();

        $this->assertStringContainsString('Вы записаны на <strong>«Стрим-анонс весенних курсов»</strong>', $html);
        $this->assertStringContainsString('16 января 2027, 19:00', $html);
        $this->assertStringContainsString('href="https://zoom.us/j/1"', $html);
    }
}
