<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\TelegramSupportAccount;
use App\Models\TelegramSupportChat;
use App\Models\TelegramSupportContact;
use App\Models\TelegramSupportMessage;
use App\Models\User;
use App\Services\ClubDmWave;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * Письма о клубе по подписке из личного аккаунта @rusamskrtam (club:dm-wave).
 *
 * Тесты держат обещания, которые дороже самого письма:
 *  1. сухой прогон и --prepare ничего не ставят в очередь;
 *  2. --apply без флага отказывается, и без утвержденной когорты — тоже;
 *  3. второй прогон не повторяет первый (журнал), а не-адресаты не попадают
 *     в когорту: без согласия, без личного чата, без входящего сообщения,
 *     служебные аккаунты и уже платные подписчики;
 *  4. письмо уходит через support-аккаунт (живая сессия @rusamskrtam), а не
 *     через Telegram Business с закрытым окном;
 *  5. цены берутся из активных тарифов, а не из текста.
 */
class ClubDmWaveTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    private Course $clubCourse;

    private TelegramSupportAccount $support;

    private string $cohortPath;

    private string $statePath;

    private string $excludedPath;

    private int $messageSeq = 500000;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-18 12:00:00');

        $this->course = Course::factory()->create([
            'slug' => 'club-wave-course',
            'title' => 'Курс А',
            'is_active' => true,
        ]);
        $this->clubCourse = Course::factory()->create([
            'slug' => 'club',
            'title' => 'Клуб',
            'is_active' => true,
        ]);

        Tariff::factory()->create([
            'course_id' => $this->clubCourse->id,
            'title' => 'Шикша — месяц',
            'price' => 2000,
            'is_active' => true,
            'membership_months' => 1,
            'membership_tier' => 'club',
        ]);
        Tariff::factory()->create([
            'course_id' => $this->clubCourse->id,
            'title' => 'Арий — месяц',
            'price' => 5000,
            'is_active' => true,
            'membership_months' => 1,
            'membership_tier' => 'top',
        ]);

        $this->support = TelegramSupportAccount::create([
            'name' => 'support',
            'session_path' => 'storage/app/testing/support-session',
            'is_enabled' => true,
        ]);

        $base = storage_path('app/testing/club-dm-wave');
        $this->cohortPath = $base.'/cohort.csv';
        $this->statePath = $base.'/state.json';
        $this->excludedPath = $base.'/excluded.csv';
        @unlink($this->cohortPath);
        @unlink($this->statePath);
        @unlink($this->excludedPath);

        config([
            'club_dm.enabled' => true,
            'club_dm.per_run' => 10,
            'club_dm.months' => 6,
            'club_dm.account_name' => 'support',
            'club_dm.link' => 'https://example.test/klub',
            'club_dm.cohort_path' => $this->cohortPath,
            'club_dm.state_path' => $this->statePath,
            'club_dm.excluded_path' => $this->excludedPath,
            'membership.club.course_slug' => 'club',
            // Fallback-цены нарочно другие: тест должен доказать, что рендер
            // берет цену из активного тарифа, а не из config.
            'membership.tiers.club.monthly_price' => 999,
            'membership.tiers.top.monthly_price' => 999,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        @unlink($this->cohortPath);
        @unlink($this->statePath);
        @unlink($this->excludedPath);
        parent::tearDown();
    }

    private function makeUser(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'name' => 'Иванов Иван Иванович',
            'wants_messenger_announcements' => true,
        ], $attributes));
    }

    private function pay(User $user, ?Course $course = null, int $amount = 5000, ?Carbon $at = null): Payment
    {
        $payment = Payment::create([
            'user_id' => $user->id,
            'course_id' => ($course ?? $this->course)->id,
            'amount' => $amount,
            'tariff' => 'full',
            'status' => 'paid',
            'is_conditional' => false,
        ]);

        if ($at !== null) {
            $payment->timestamps = false;
            $payment->forceFill(['created_at' => $at])->save();
        }

        return $payment;
    }

    private function attachChat(
        User $user,
        string $type = 'private',
        bool $incoming = true,
        ?int $telegramChatId = null,
    ): TelegramSupportChat {
        $chatTelegramId = $telegramChatId ?? ($type === 'private' ? 200000 + $user->id : -1000000 - $user->id);

        $chat = TelegramSupportChat::create([
            'telegram_chat_id' => $chatTelegramId,
            'linked_user_id' => $user->id,
            'type' => $type,
            'first_seen_at' => now()->subDays(10),
            'last_message_at' => now()->subDay(),
        ]);

        $contact = TelegramSupportContact::create([
            'telegram_user_id' => 200000 + $user->id,
            'telegram_support_chat_id' => $chat->id,
            'linked_user_id' => $user->id,
            'name' => $user->name,
            'first_seen_at' => now()->subDays(10),
            'first_inbound_at' => now()->subDays(10),
        ]);

        if ($incoming) {
            $this->incoming($chat, $contact, $this->support->id);
        }

        return $chat;
    }

    private function incoming(
        TelegramSupportChat $chat,
        TelegramSupportContact $contact,
        int $accountId,
    ): TelegramSupportMessage {
        return TelegramSupportMessage::create([
            'telegram_support_account_id' => $accountId,
            'telegram_support_chat_id' => $chat->id,
            'telegram_support_contact_id' => $contact->id,
            'telegram_chat_id' => $chat->telegram_chat_id,
            'telegram_message_id' => ++$this->messageSeq,
            'direction' => 'incoming',
            'role' => 'user',
            'text' => 'Намасте!',
            'sent_at' => now()->subDay(),
        ]);
    }

    /** @return array{0:User, 1:TelegramSupportChat} */
    private function makeReadyPayer(string $name = 'Иванов Иван Иванович'): array
    {
        $user = $this->makeUser(['name' => $name]);
        $this->pay($user);
        $chat = $this->attachChat($user);

        return [$user, $chat];
    }

    private function allowTelegramGuard(): void
    {
        Redis::shouldReceive('set')->zeroOrMoreTimes()->andReturn(true);
        Redis::shouldReceive('del')->zeroOrMoreTimes()->andReturn(1);
    }

    /** @test */
    public function it_builds_a_cohort_only_from_consenting_recent_payers_with_a_private_dialog(): void
    {
        [$ready] = $this->makeReadyPayer();

        $noConsent = $this->makeUser([
            'name' => 'Без Согласия',
            'wants_messenger_announcements' => false,
        ]);
        $this->pay($noConsent);
        $this->attachChat($noConsent);

        $noChat = $this->makeUser(['name' => 'Без Диалога']);
        $this->pay($noChat);

        $groupOnly = $this->makeUser(['name' => 'Только Группа']);
        $this->pay($groupOnly);
        $this->attachChat($groupOnly, 'group');

        $noInbound = $this->makeUser(['name' => 'Без Входящих']);
        $this->pay($noInbound);
        $this->attachChat($noInbound, 'private', false);

        $member = $this->makeUser(['name' => 'Уже Подписан']);
        $this->pay($member);
        $this->attachChat($member);
        ClubMembership::create([
            'user_id' => $member->id,
            'tier_code' => 'club',
            'term_months' => 1,
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->addDays(27),
            'grace_until' => now()->addDays(30),
            'grace_days' => 3,
            'source' => 'manual',
        ]);

        $teacher = $this->makeUser(['name' => 'Преподаватель']);
        $teacher->forceFill(['role' => 'teacher'])->save();
        $this->pay($teacher);
        $this->attachChat($teacher);

        $old = $this->makeUser(['name' => 'Старый Платеж']);
        $this->pay($old, null, 5000, now()->subMonths(7));
        $this->attachChat($old);

        $clubOnly = $this->makeUser(['name' => 'Только Клуб']);
        $this->pay($clubOnly, $this->clubCourse, 2000);
        $this->attachChat($clubOnly);

        $snapshot = app(ClubDmWave::class)->snapshot();

        $this->assertSame(1, $snapshot['counts']['ready']);
        $this->assertSame(1, $snapshot['counts']['no_consent']);
        $this->assertSame(1, $snapshot['counts']['no_chat']);
        $this->assertSame(1, $snapshot['counts']['no_private_chat']);
        $this->assertSame(1, $snapshot['counts']['no_inbound']);
        $this->assertSame(1, $snapshot['counts']['active_member']);
        $this->assertSame(1, $snapshot['counts']['internal']);
        $this->assertSame($ready->id, $snapshot['ready'][0]['uid']);
    }

    /** @test */
    public function it_skips_opted_out_users_who_are_already_paying_members_or_are_staff_but_keeps_consenting_ones(): void
    {
        [$ready] = $this->makeReadyPayer();

        $noConsent = $this->makeUser([
            'name' => 'Без Согласия',
            'wants_messenger_announcements' => false,
        ]);
        $this->pay($noConsent);
        $this->attachChat($noConsent);

        $admin = $this->makeUser(['name' => 'Админ']);
        $admin->forceFill(['role' => 'super_admin'])->save();
        $this->pay($admin);
        $this->attachChat($admin);

        $member = $this->makeUser(['name' => 'Уже Подписан']);
        $this->pay($member);
        $this->attachChat($member);
        ClubMembership::create([
            'user_id' => $member->id,
            'tier_code' => 'top',
            'term_months' => 1,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(29),
            'grace_until' => now()->addDays(32),
            'grace_days' => 3,
            'source' => 'manual',
        ]);

        $snapshot = app(ClubDmWave::class)->snapshot();

        $this->assertSame(1, $snapshot['counts']['ready']);
        $this->assertSame($ready->id, $snapshot['ready'][0]['uid']);
        $this->assertSame(1, $snapshot['counts']['no_consent']);
        $this->assertSame(1, $snapshot['counts']['active_member']);
        $this->assertSame(1, $snapshot['counts']['internal']);
    }

    /** @test */
    public function prepare_writes_the_cohort_and_the_reasons_file_without_queueing(): void
    {
        [$ready, $chat] = $this->makeReadyPayer();

        $noChat = $this->makeUser(['name' => 'Без Диалога']);
        $this->pay($noChat);

        $this->artisan('club:dm-wave --prepare')->assertSuccessful();

        $this->assertFileExists($this->cohortPath);
        $this->assertFileExists($this->excludedPath);
        $cohort = file_get_contents($this->cohortPath);
        $this->assertStringContainsString('uid,chat_id,name', $cohort);
        $this->assertStringContainsString((string) $ready->id.','.$chat->telegram_chat_id, $cohort);
        $excludedRows = array_map(
            static fn (string $line): array => str_getcsv($line),
            file($this->excludedPath, FILE_IGNORE_NEW_LINES) ?: [],
        );
        $this->assertSame(['uid', 'name', 'reason'], $excludedRows[0]);
        $this->assertContains([(string) $noChat->id, 'Без Диалога', 'no_chat'], $excludedRows);

        $this->assertSame(0, TelegramSupportMessage::query()->where('direction', 'outgoing')->count());
        $this->assertFileDoesNotExist($this->statePath);
    }

    /** @test */
    public function apply_refuses_when_the_flag_is_off_and_queues_nothing(): void
    {
        config(['club_dm.enabled' => false]);
        [$user] = $this->makeReadyPayer();
        app(ClubDmWave::class)->prepare();

        $this->artisan('club:dm-wave --apply')->assertFailed();

        $this->assertSame(0, TelegramSupportMessage::query()->where('direction', 'outgoing')->count());
        $this->assertFileDoesNotExist($this->statePath);
    }

    /** @test */
    public function apply_queues_once_and_uses_the_personal_text_prices_and_support_account(): void
    {
        $this->allowTelegramGuard();
        [$user] = $this->makeReadyPayer();
        app(ClubDmWave::class)->prepare();

        $this->artisan('club:dm-wave --apply')->assertSuccessful();
        $this->artisan('club:dm-wave --apply')->assertSuccessful();

        $messages = TelegramSupportMessage::query()
            ->where('direction', 'outgoing')
            ->where('telegram_support_account_id', $this->support->id)
            ->get();

        $this->assertCount(1, $messages);
        $message = $messages->first();
        $this->assertSame(ClubDmWave::VIA, data_get($message->raw_payload, 'via'));
        $this->assertTrue((bool) data_get($message->raw_payload, 'pending_delivery'));
        $this->assertStringContainsString('Намасте, Иван!', (string) $message->text);
        $this->assertStringContainsString('2 000', (string) $message->text);
        $this->assertStringContainsString('5 000', (string) $message->text);
        $this->assertStringContainsString('https://example.test/klub', (string) $message->text);
        $this->assertStringContainsString('https://t.me/samskrte/717', (string) $message->text);
        $this->assertStringContainsString('отдел заботы', (string) $message->text);
        $this->assertStringContainsString('на грани закрытия', (string) $message->text);
        $this->assertStringContainsString('Часть этого функционала еще дорабатываем.', (string) $message->text);
        $this->assertStringNotContainsString('{', (string) $message->text);

        $state = json_decode((string) file_get_contents($this->statePath), true);
        $this->assertSame('queued', $state[$user->id.':'.$messages->first()->telegram_chat_id]['status'] ?? null);
    }

    /** @test */
    public function apply_uses_the_support_lane_even_when_the_chat_has_a_business_account_message(): void
    {
        $this->allowTelegramGuard();
        $business = TelegramSupportAccount::create([
            'name' => 'telegram-business',
            'session_path' => 'storage/app/testing/business-session',
            'is_enabled' => true,
        ]);

        [$user] = $this->makeReadyPayer();
        $chat = TelegramSupportChat::query()->where('linked_user_id', $user->id)->firstOrFail();
        $contact = TelegramSupportContact::query()->where('linked_user_id', $user->id)->firstOrFail();
        $this->incoming($chat, $contact, (int) $business->id);
        app(ClubDmWave::class)->prepare();

        $this->artisan('club:dm-wave --apply')->assertSuccessful();

        $message = TelegramSupportMessage::query()
            ->where('direction', 'outgoing')
            ->where('telegram_chat_id', $chat->telegram_chat_id)
            ->firstOrFail();

        $this->assertSame($this->support->id, $message->telegram_support_account_id);
        $this->assertNotSame($business->id, $message->telegram_support_account_id);
    }

    /** @test */
    public function apply_honours_the_per_run_limit_and_never_repeats_a_queued_recipient(): void
    {
        $this->allowTelegramGuard();
        $this->makeReadyPayer('Первый Получатель');
        $this->makeReadyPayer('Второй Получатель');
        app(ClubDmWave::class)->prepare();

        $this->artisan('club:dm-wave --apply --limit=1')->assertSuccessful();
        $this->assertSame(1, TelegramSupportMessage::query()->where('direction', 'outgoing')->count());

        $this->artisan('club:dm-wave --apply --limit=1')->assertSuccessful();
        $this->assertSame(2, TelegramSupportMessage::query()->where('direction', 'outgoing')->count());

        $this->artisan('club:dm-wave --apply --limit=1')->assertSuccessful();
        $this->assertSame(2, TelegramSupportMessage::query()->where('direction', 'outgoing')->count());
    }

    /** @test */
    public function apply_skips_a_recipient_who_became_an_active_member_after_prepare(): void
    {
        $this->allowTelegramGuard();
        [$user] = $this->makeReadyPayer();
        app(ClubDmWave::class)->prepare();

        ClubMembership::create([
            'user_id' => $user->id,
            'tier_code' => 'club',
            'term_months' => 1,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addMonth(),
            'grace_until' => now()->addMonth()->addDays(3),
            'grace_days' => 3,
            'source' => 'manual',
        ]);

        $this->artisan('club:dm-wave --apply')->assertSuccessful();

        $this->assertSame(0, TelegramSupportMessage::query()->where('direction', 'outgoing')->count());
        $this->assertFileDoesNotExist($this->statePath);
    }

    /** @test */
    public function club_dm_wave_is_not_scheduled_while_disabled(): void
    {
        config(['club_dm.enabled' => false]);
        $this->assertStringNotContainsString('club:dm-wave', $this->scheduledCommands());
    }

    /** @test */
    public function club_dm_wave_is_scheduled_once_enabled(): void
    {
        config(['club_dm.enabled' => true]);
        $this->assertStringContainsString('club:dm-wave', $this->scheduledCommands());
    }

    /** Все команды, реально стоящие в расписании этого процесса. */
    private function scheduledCommands(): string
    {
        $schedule = app(Schedule::class);

        return collect($schedule->events())
            ->map(static fn ($event): string => (string) ($event->command ?? ''))
            ->implode("\n");
    }
}
