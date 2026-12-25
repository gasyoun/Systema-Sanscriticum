<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Filament\Pages\TelegramSupportDraftQueue;
use App\Models\SupportAiReplyEvent;
use App\Models\SupportAnswerSuggestion;
use App\Models\TelegramSupportAccount;
use App\Models\TelegramSupportChat;
use App\Models\TelegramSupportMessage;
use App\Models\User;
use App\Services\DebtDmWave;
use App\Services\Support\SupportDmAutoReply;
use App\Services\Support\SupportDraftReplyLookup;
use App\Services\Support\SupportHintSendButton;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * H3999 (рулинг I1b): очередь черновиков — единственный путь отправки для
 * черновиков draft_only (деньги, доступ, сертификат), у которых кнопки в
 * Telegram нет вовсе.
 *
 * Отправка идёт тем же {@see SupportHintSendButton::deliver()},
 * что и кнопка: тест это и проверяет — по одному исходящему на черновик,
 * повторное нажатие ничего не добавляет.
 */
class TelegramSupportDraftQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-06 12:00:00');

        config([
            'features.support_draft_queue' => true,
            'features.support_dm_auto_reply' => true,
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.admin_id' => '111',
        ]);

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array{0: SupportAnswerSuggestion, 1: User} */
    private function pendingDraft(string $text = 'К оплате остаётся 12 000 ₽.'): array
    {
        $account = TelegramSupportAccount::firstOrCreate(['name' => 'support']);
        $student = User::factory()->create(['name' => 'Студент Тест']);
        $chat = TelegramSupportChat::firstOrCreate(
            ['telegram_chat_id' => 9701],
            ['linked_user_id' => $student->id, 'last_message_at' => now()],
        );

        $incoming = TelegramSupportMessage::create([
            'telegram_support_account_id' => $account->id,
            'telegram_support_chat_id' => $chat->id,
            'telegram_chat_id' => 9701,
            'telegram_message_id' => random_int(1, 1_000_000),
            'direction' => 'incoming',
            'text' => 'какой у меня остаток по оплате?',
            'sent_at' => now(),
        ]);

        $draft = SupportAnswerSuggestion::create([
            'user_id' => $student->id,
            'source_type' => SupportAnswerSuggestion::SOURCE_TELEGRAM_SUPPORT_MESSAGE,
            'source_id' => $incoming->id,
            'category' => SupportAnswerSuggestion::CATEGORY_PAYMENT,
            'draft_text' => $text,
            'status' => SupportAnswerSuggestion::STATUS_PENDING,
            'facts' => [
                'kind' => 'facts',
                'fact_type' => 'balance',
                'send_policy' => 'draft_only',
            ],
        ]);

        return [$draft, $student];
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => Roles::ADMIN]);
    }

    public function test_a_teacher_cannot_open_the_queue(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER]));
        $this->assertFalse(TelegramSupportDraftQueue::canAccess());

        $this->actingAs($this->admin());
        $this->assertTrue(TelegramSupportDraftQueue::canAccess());
    }

    public function test_the_flag_hides_the_page_entirely(): void
    {
        config(['features.support_draft_queue' => false]);

        $this->actingAs($this->admin());

        $this->assertFalse(TelegramSupportDraftQueue::canAccess());
        $this->assertFalse(TelegramSupportDraftQueue::shouldRegisterNavigation());
    }

    public function test_the_queue_shows_the_pending_draft_with_the_student_question(): void
    {
        [$draft] = $this->pendingDraft();

        Livewire::actingAs($this->admin())
            ->test(TelegramSupportDraftQueue::class)
            ->assertSee('К оплате остаётся')
            ->assertSee('какой у меня остаток по оплате?')
            ->assertSee('требует проверки');

        $this->assertSame(SupportAnswerSuggestion::STATUS_PENDING, $draft->fresh()->status);
    }

    public function test_send_delivers_once_and_a_second_press_adds_nothing(): void
    {
        [$draft, $student] = $this->pendingDraft();

        $page = Livewire::actingAs($this->admin())->test(TelegramSupportDraftQueue::class);
        $page->call('send', $draft->id);

        $outgoing = TelegramSupportMessage::query()->where('direction', 'outgoing')->get();
        $this->assertCount(1, $outgoing);
        $this->assertStringContainsString('К оплате остаётся', (string) $outgoing->first()->text);
        $this->assertSame($student->id, (int) $draft->fresh()->user_id);
        $this->assertSame(SupportAnswerSuggestion::STATUS_ACCEPTED, $draft->fresh()->status);

        $this->assertSame(
            1,
            SupportAiReplyEvent::query()
                ->where('event_type', TelegramSupportDraftQueue::EVENT_QUEUE_SENT)
                ->count(),
        );

        // Черновик уже не pending — повторное нажатие не находит его вовсе.
        $page->call('send', $draft->id);

        $this->assertSame(1, TelegramSupportMessage::query()->where('direction', 'outgoing')->count());
    }

    public function test_edit_keeps_the_draft_sendable_and_sends_the_edited_text(): void
    {
        [$draft] = $this->pendingDraft();

        $page = Livewire::actingAs($this->admin())->test(TelegramSupportDraftQueue::class);
        $page->call('startEdit', $draft->id)
            ->assertSet('editingText', 'К оплате остаётся 12 000 ₽.')
            ->set('editingText', 'Остаток по вашему курсу — 12 000 ₽, ссылка на оплату в кабинете.')
            ->call('saveEdit');

        $draft->refresh();
        $this->assertSame(
            SupportAnswerSuggestion::STATUS_PENDING,
            $draft->status,
            'Правка не закрывает черновик — иначе отправить его стало бы нельзя.',
        );
        $this->assertTrue($draft->facts['edited']);

        $page->call('send', $draft->id);

        $outgoing = TelegramSupportMessage::query()->where('direction', 'outgoing')->first();
        $this->assertNotNull($outgoing);
        $this->assertStringContainsString('ссылка на оплату в кабинете', (string) $outgoing->text);

        // H3999: правленый черновик закрывается как «отредактирован», а не
        // «принят как есть» — иначе неделя точности считала бы правки успехами.
        $this->assertSame(SupportAnswerSuggestion::STATUS_EDITED, $draft->fresh()->status);
    }

    public function test_an_empty_edit_is_refused(): void
    {
        [$draft] = $this->pendingDraft();

        Livewire::actingAs($this->admin())
            ->test(TelegramSupportDraftQueue::class)
            ->call('startEdit', $draft->id)
            ->set('editingText', '   ')
            ->call('saveEdit');

        $this->assertSame('К оплате остаётся 12 000 ₽.', (string) $draft->fresh()->draft_text);
    }

    public function test_skip_closes_the_draft_and_sends_nothing(): void
    {
        [$draft] = $this->pendingDraft();

        Livewire::actingAs($this->admin())
            ->test(TelegramSupportDraftQueue::class)
            ->call('skip', $draft->id);

        $draft->refresh();
        $this->assertSame(SupportAnswerSuggestion::STATUS_DISCARDED, $draft->status);
        $this->assertNotNull($draft->resolved_at);
        $this->assertSame(0, TelegramSupportMessage::query()->where('direction', 'outgoing')->count());
    }

    /** Исходящее в чате вопроса, пришедшее через $seconds секунд. */
    private function outgoingAfter(
        SupportAnswerSuggestion $draft,
        int $seconds,
        string $text = 'Остаток 12 000 ₽, ссылка в кабинете.',
        array $attributes = [],
    ): TelegramSupportMessage {
        $question = TelegramSupportMessage::query()->findOrFail($draft->source_id);

        return TelegramSupportMessage::create([
            'telegram_support_account_id' => $question->telegram_support_account_id,
            'telegram_support_chat_id' => $question->telegram_support_chat_id,
            'telegram_chat_id' => $question->telegram_chat_id,
            'telegram_message_id' => random_int(1_000_001, 9_000_000),
            'direction' => 'outgoing',
            'responder_type' => 'unknown',
            'text' => $text,
            'sent_at' => $question->sent_at->copy()->addSeconds($seconds),
            ...$attributes,
        ]);
    }

    private function assertNothingQueued(int $alreadyOutgoing = 0): void
    {
        $this->assertSame($alreadyOutgoing, TelegramSupportMessage::query()->where('direction', 'outgoing')->count());
    }

    private function assertStillWaiting(): void
    {
        Livewire::actingAs($this->admin())
            ->test(TelegramSupportDraftQueue::class)
            ->assertSee('какой у меня остаток по оплате?')
            ->assertDontSee('отвеченные:');
    }

    public function test_an_answered_question_leaves_the_list_and_cannot_be_sent(): void
    {
        [$draft] = $this->pendingDraft();
        $this->outgoingAfter($draft, 60, 'Ответил вам вручную.');

        $page = Livewire::actingAs($this->admin())->test(TelegramSupportDraftQueue::class);
        $page->assertDontSee('какой у меня остаток по оплате?')
            ->assertSee('Показать отвеченные: 1')
            ->call('toggleAnswered')
            ->assertSee('какой у меня остаток по оплате?')
            ->assertSee('Ответил вам вручную.')
            ->assertDontSeeHtml('wire:click="send('.$draft->id.')"');

        $page->call('send', $draft->id);

        $this->assertNothingQueued(alreadyOutgoing: 1);
        $this->assertSame(SupportAnswerSuggestion::STATUS_PENDING, $draft->fresh()->status);
    }

    public function test_an_answer_that_arrives_while_the_page_is_open_blocks_the_send(): void
    {
        [$draft] = $this->pendingDraft();

        $page = Livewire::actingAs($this->admin())->test(TelegramSupportDraftQueue::class);
        $page->assertSeeHtml('wire:click="send('.$draft->id.')"');

        $this->outgoingAfter($draft, 90);
        $page->call('send', $draft->id);

        $this->assertNothingQueued(alreadyOutgoing: 1);
    }

    public function test_an_old_draft_stays_visible_but_cannot_be_sent(): void
    {
        [$draft] = $this->pendingDraft();
        Carbon::setTestNow(now()->addDays(7)->addMinute());

        $page = Livewire::actingAs($this->admin())->test(TelegramSupportDraftQueue::class);
        $page->assertSee('какой у меня остаток по оплате?')
            ->assertSee('старше 7 дн.')
            ->assertDontSeeHtml('wire:click="send('.$draft->id.')"')
            ->assertSeeHtml('wire:click="skip('.$draft->id.')"')
            ->call('startEdit', $draft->id)
            ->assertSet('editingId', null)
            ->call('send', $draft->id);

        $this->assertNothingQueued();
        $this->assertSame(SupportAnswerSuggestion::STATUS_PENDING, $draft->fresh()->status);
    }

    public function test_a_draft_exactly_at_the_limit_is_still_sendable(): void
    {
        [$draft] = $this->pendingDraft();
        Carbon::setTestNow(now()->addDays(7));

        Livewire::actingAs($this->admin())
            ->test(TelegramSupportDraftQueue::class)
            ->call('send', $draft->id);

        $this->assertNothingQueued(alreadyOutgoing: 1);
        $this->assertSame(SupportAnswerSuggestion::STATUS_ACCEPTED, $draft->fresh()->status);
    }

    public function test_the_instant_greeting_is_not_an_answer(): void
    {
        [$draft] = $this->pendingDraft();
        $this->outgoingAfter($draft, 0, 'Намо намах!');
        $this->outgoingAfter($draft, 2, 'Вы приняли политику конфиденциальности');

        $this->assertStillWaiting();
    }

    public function test_a_message_sent_before_the_question_is_not_an_answer(): void
    {
        [$draft] = $this->pendingDraft();
        $this->outgoingAfter($draft, -600);

        $this->assertStillWaiting();
    }

    public function test_an_auto_ack_and_an_automated_wave_are_not_answers_but_a_bot_fact_reply_is(): void
    {
        [$draft] = $this->pendingDraft();
        $ai = fn (string $via): array => ['responder_type' => 'ai', 'raw_payload' => ['via' => $via]];

        $ack = $this->outgoingAfter($draft, 30, 'Приняли, ответим.', $ai(SupportDmAutoReply::VIA));
        SupportAiReplyEvent::create([
            'telegram_support_message_id' => $ack->id,
            'event_type' => SupportDmAutoReply::EVENT_SENT,
            'meta' => ['kind' => 'ack'],
        ]);
        $this->outgoingAfter($draft, 60, 'Напоминаем об оплате.', $ai(DebtDmWave::VIA));

        $this->assertStillWaiting();

        $this->outgoingAfter($draft, 90, 'Остаток 12 000 ₽.', $ai(SupportDmAutoReply::VIA));

        $this->assertNotNull(app(SupportDraftReplyLookup::class)->replyTo($draft));
    }

    public function test_an_undelivered_reply_is_not_an_answer(): void
    {
        [$draft] = $this->pendingDraft();
        $this->outgoingAfter($draft, 60, 'Не дошло.', [
            'raw_payload' => ['pending_delivery' => true, 'delivery_failed_at' => now()->toIso8601String()],
        ]);

        $this->assertStillWaiting();
    }

    public function test_a_broadcast_is_not_an_answer(): void
    {
        [$draft] = $this->pendingDraft();
        $text = 'Добрый день! Приглашаем вас на новый курс грамматики санскрита.';
        $this->outgoingAfter($draft, 3600, $text);

        foreach ([9702, 9703] as $i => $chatId) {
            if ($i === 1) {
                $this->assertNotNull(
                    app(SupportDraftReplyLookup::class)->replyTo($draft),
                    'Один другой чат с тем же текстом — ещё не рассылка.',
                );
            }

            $chat = TelegramSupportChat::create(['telegram_chat_id' => $chatId, 'last_message_at' => now()]);
            $this->outgoingAfter($draft, 3700, $text, [
                'telegram_support_chat_id' => $chat->id,
                'telegram_chat_id' => $chatId,
            ]);
        }

        $this->assertStillWaiting();
    }

    public function test_in_a_group_only_a_direct_reply_is_an_answer(): void
    {
        [$draft] = $this->pendingDraft();
        $question = TelegramSupportMessage::query()->findOrFail($draft->source_id);
        $question->forceFill(['telegram_chat_id' => -1009701])->save();

        $this->outgoingAfter($draft, 60, 'Всем: занятие в 18:00.');
        $this->assertStillWaiting();

        $this->outgoingAfter($draft, 120, 'Остаток 12 000 ₽.', [
            'raw_payload' => ['reply_to_msg_id' => $question->telegram_message_id],
        ]);
        $this->assertSame('Остаток 12 000 ₽.', app(SupportDraftReplyLookup::class)->replyTo($draft)['text'] ?? null);
    }

    public function test_answered_drafts_do_not_push_an_older_waiting_question_off_the_page(): void
    {
        [$waiting] = $this->pendingDraft();
        $chat = TelegramSupportChat::create(['telegram_chat_id' => 9704, 'last_message_at' => now()]);

        for ($i = 0; $i < 55; $i++) {
            [$answered] = $this->pendingDraft("Ответ {$i}");
            TelegramSupportMessage::query()->whereKey($answered->source_id)
                ->update(['telegram_support_chat_id' => $chat->id, 'telegram_chat_id' => 9704]);
            $this->outgoingAfter($answered, 60, "Ответили {$i}");
        }

        Livewire::actingAs($this->admin())
            ->test(TelegramSupportDraftQueue::class)
            ->assertSeeHtml('wire:click="send('.$waiting->id.')"')
            ->assertSee('Показать отвеченные: 55');
    }
}
