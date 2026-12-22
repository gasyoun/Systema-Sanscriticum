<?php

declare(strict_types=1);

namespace Tests\Feature\Crm;

use App\Models\ChatMessage;
use App\Models\Course;
use App\Models\Lead;
use App\Models\PaymentPromise;
use App\Models\SupportConversation;
use App\Models\TelegramSupportAccount;
use App\Models\TelegramSupportChat;
use App\Models\TelegramSupportContact;
use App\Models\TelegramSupportMessage;
use App\Models\User;
use App\Services\Support\UnifiedInboxReader;
use App\Services\WorkQueueReport;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * Агрегатор «Моя работа сегодня» (H221): каждый из четырёх бакетов наполняется
 * из реальных сигналов и попадает в счётчики.
 */
class WorkQueueReportTest extends TestCase
{
    use RefreshDatabase;

    private function report(): WorkQueueReport
    {
        return app(WorkQueueReport::class);
    }

    /** @test */
    public function all_four_buckets_populate_from_seeded_signals(): void
    {
        // 1) Лид на контакт сегодня.
        Lead::create([
            'name' => 'Лид Сегодня',
            'contact' => 'tg:@lead',
            'status' => 'new',
            'next_contact_at' => now()->toDateString(),
        ]);
        // Лид не должен попасть: контакт в будущем.
        Lead::create([
            'name' => 'Лид Завтра',
            'contact' => 'tg:@later',
            'status' => 'new',
            'next_contact_at' => now()->addWeek()->toDateString(),
        ]);
        // Лид не должен попасть: конверсия.
        Lead::create([
            'name' => 'Лид Конверсия',
            'contact' => 'tg:@won',
            'status' => 'converted',
            'next_contact_at' => now()->subDay()->toDateString(),
        ]);

        // 2) Просроченное обещание (installment_group_id — чтобы не дёргать нотифаер).
        $course = Course::factory()->create();
        $debtor = User::factory()->create();
        PaymentPromise::create([
            'user_id' => $debtor->id,
            'course_id' => $course->id,
            'promised_at' => now()->subDays(3)->toDateString(),
            'status' => PaymentPromise::STATUS_ACTIVE,
            'installment_group_id' => 'grp-test',
        ]);

        // 3) Застрявший студент: заходил, но 20 дней неактивен.
        User::factory()->create([
            'role' => null,
            'last_login_at' => now()->subDays(40),
            'last_activity_at' => now()->subDays(20),
        ]);

        // 4) Поддержка без ответа: открытый тред, последнее сообщение входящее 4 ч назад.
        $student = User::factory()->create();
        SupportConversation::create([
            'user_id' => $student->id,
            'status' => SupportConversation::STATUS_OPEN,
            'last_message_at' => now()->subHours(4),
        ]);
        $msg = ChatMessage::create([
            'user_id' => $student->id,
            'role' => 'user',
            'text' => 'Помогите с оплатой',
            'is_read' => false,
        ]);
        $msg->forceFill(['created_at' => now()->subHours(4)])->save();

        $report = $this->report();

        $this->assertCount(1, $report->leadsToContact(), 'лиды на контакт сегодня');
        $this->assertGreaterThanOrEqual(1, $report->overduePromises()->count(), 'обещания');
        $this->assertGreaterThanOrEqual(1, $report->stuckStudents()->count(), 'риск оттока');
        $this->assertCount(1, $report->unansweredSupport(), 'поддержка без ответа');

        $counts = $report->counts();
        $this->assertSame(1, $counts['leads']);
        $this->assertSame(1, $counts['support']);
    }

    /** @test */
    public function support_bucket_excludes_recently_answered_threads(): void
    {
        $student = User::factory()->create();
        SupportConversation::create([
            'user_id' => $student->id,
            'status' => SupportConversation::STATUS_OPEN,
            'last_message_at' => now(),
        ]);
        // Последнее сообщение — ответ куратора: тред НЕ ждёт ответа.
        ChatMessage::create([
            'user_id' => $student->id,
            'role' => 'user',
            'text' => 'вопрос',
            'is_read' => true,
        ])->forceFill(['created_at' => now()->subHours(5)])->save();
        ChatMessage::create([
            'user_id' => $student->id,
            'role' => 'curator',
            'text' => 'ответ',
            'is_read' => true,
        ])->forceFill(['created_at' => now()->subHour()])->save();

        $this->assertCount(0, $this->report()->unansweredSupport());
    }

    public function test_support_queue_includes_older_unanswered_threads_beyond_first_page(): void
    {
        config(['features.crm_cockpit' => true]);
        $this->travelTo(now()->setDate(2026, 12, 19)->setTime(12, 0));
        $manager = User::factory()->create(['role' => Roles::MANAGER]);
        $make = static function (string $name, int $hours, string $status = SupportConversation::STATUS_OPEN): array {
            $student = User::factory()->create(['name' => $name]);
            $sentAt = now()->subHours($hours);
            $conversation = SupportConversation::create([
                'user_id' => $student->id, 'status' => $status, 'last_message_at' => $sentAt,
            ]);
            ChatMessage::create(['user_id' => $student->id, 'role' => 'user', 'text' => 'Синтетическое', 'is_read' => false])
                ->forceFill(['created_at' => $sentAt])->save();

            return [$student, $conversation];
        };
        for ($i = 0; $i < 100; $i++) {
            $make('Свежий '.$i, 1);
        }
        [$old, $oldThread] = $make('Старое обращение', 6);
        [$responded] = $make('Последний ответ в TG', 5);
        [$channelTie] = $make('Ответ TG в ту же секунду', 5);
        [$contactOnly, $contactThread] = $make('Входящее из группы TG', 7);
        [$sameChannelTie] = $make('Два веб-сообщения в ту же секунду', 8);
        $make('Закрытый', 8, SupportConversation::STATUS_CLOSED);
        ChatMessage::create(['user_id' => $sameChannelTie->id, 'role' => 'curator', 'text' => 'Синтетический ответ', 'is_read' => true])
            ->forceFill(['created_at' => now()->subHours(8)])->save();

        $account = TelegramSupportAccount::create(['name' => 'fixture']);
        foreach ([[$responded, 901, 1, 'outgoing', 'private'], [$channelTie, 902, 5, 'outgoing', 'private'], [$contactOnly, 903, 4, 'incoming', 'group']] as [$student, $chatId, $hours, $direction, $type]) {
            $chat = TelegramSupportChat::create([
                'telegram_chat_id' => $chatId, 'type' => $type, 'linked_user_id' => $type === 'private' ? $student->id : null,
            ]);
            $contact = TelegramSupportContact::create([
                'telegram_user_id' => $chatId + 1000, 'telegram_support_chat_id' => $chat->id, 'linked_user_id' => $student->id,
            ]);
            TelegramSupportMessage::create([
                'telegram_support_account_id' => $account->id, 'telegram_support_chat_id' => $chat->id,
                'telegram_support_contact_id' => $contact->id, 'telegram_chat_id' => $chatId, 'telegram_message_id' => 1,
                'direction' => $direction, 'text' => 'Синтетическое TG', 'sent_at' => now()->subHours($hours),
            ]);
        }

        $reader = app(UnifiedInboxReader::class);
        $expected = SupportConversation::query()->where('status', '!=', SupportConversation::STATUS_CLOSED)
            ->orderByDesc('last_message_at')->orderByDesc('id')->get()->filter(function ($thread) use ($reader) {
                $last = $reader->forUser($thread->user_id)->last();

                return $last && $last->isIncoming() && ! $last->sentAt->gt(now()->subHours(3));
            })->take(WorkQueueReport::LIMIT)->pluck('id')->values()->all();
        $this->assertContains($oldThread->id, $expected);
        $this->assertContains($contactThread->id, $expected);
        $this->assertSame($expected, $this->report()->unansweredSupport()->pluck('conversation.id')->all());

        $page = $this->actingAs($manager)->get('/admin/work-queue')->assertOk();
        $rows = new Crawler($page->getContent());
        $names = $rows->filter('[wire\\:key^="support-"] .wq-name')->each(fn ($row) => $row->text());
        $this->assertContains('Старое обращение', $names);
        $this->assertContains('Входящее из группы TG', $names);
        $this->assertNotContains('Последний ответ в TG', $names);
        $this->assertNotContains('Ответ TG в ту же секунду', $names);
        $this->assertNotContains('Закрытый', $names);
    }

    public function test_support_queue_stops_after_fifty_matching_threads_in_order(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 19)->setTime(12, 0));
        $ids = [];
        for ($i = 0; $i < 52; $i++) {
            $student = User::factory()->create();
            $sentAt = now()->subHours(4)->subMinutes($i);
            $thread = SupportConversation::create([
                'user_id' => $student->id, 'status' => SupportConversation::STATUS_OPEN, 'last_message_at' => $sentAt,
            ]);
            ChatMessage::create(['user_id' => $student->id, 'role' => 'user', 'text' => 'Синтетическое', 'is_read' => false])
                ->forceFill(['created_at' => $sentAt])->save();
            $ids[] = $thread->id;
        }
        DB::enableQueryLog();
        try {
            $this->assertSame(array_slice($ids, 0, 50), $this->report()->unansweredSupport()->pluck('conversation.id')->all());
            $queries = collect(DB::getQueryLog())->pluck('query')
                ->map(fn (string $sql) => strtolower(str_replace(['"', '`'], '', $sql)));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $web = $queries->filter(fn ($sql) => str_contains($sql, 'from chat_messages'));
        $telegram = $queries->filter(fn ($sql) => str_contains($sql, 'from telegram_support_messages'));
        $this->assertCount(50, $web);
        $this->assertCount(50, $telegram);
        $this->assertTrue($web->every(fn ($sql) => str_starts_with($sql, 'select role, created_at') && str_contains($sql, 'limit 2')));
        $this->assertTrue($telegram->every(fn ($sql) => str_starts_with($sql, 'select direction, sent_at') && str_contains($sql, 'limit 2')));
    }

    public function test_work_queue_shows_whole_hours_for_unanswered_support_under_a_day(): void
    {
        config(['features.crm_cockpit' => true]);
        $this->travelTo(now()->setDate(2026, 12, 19)->setTime(12, 0));
        $manager = User::factory()->create(['role' => Roles::MANAGER]);

        foreach ([2, 3, 4, 23, 24, 192] as $hours) {
            $student = User::factory()->create(['name' => 'Ожидание '.$hours]);
            $sentAt = now()->subHours($hours)->subMinutes($hours === 4 ? 59 : 0);
            SupportConversation::create([
                'user_id' => $student->id,
                'status' => SupportConversation::STATUS_OPEN,
                'last_message_at' => $sentAt,
            ]);
            ChatMessage::create([
                'user_id' => $student->id,
                'role' => 'user',
                'text' => 'Синтетическое обращение',
                'is_read' => false,
            ])->forceFill(['created_at' => $sentAt])->save();
        }

        $response = $this->actingAs($manager)->get('/admin/work-queue');
        $response->assertOk();
        $rows = new Crawler($response->getContent());
        $waiting = $rows->filter('[wire\\:key^="support-"] .wq-main')
            ->each(fn ($row) => [$row->filter('.wq-name')->text(), $row->filter('.wq-meta')->text()]);
        $this->assertSame([
            ['Ожидание 3', 'ждет 3 ч'],
            ['Ожидание 4', 'ждет 4 ч'],
            ['Ожидание 23', 'ждет 23 ч'],
            ['Ожидание 24', 'ждет 1 день'],
            ['Ожидание 192', 'ждет 1 неделю'],
        ], $waiting);
        $response->assertSeeText('Поддержка без ответа от 3 ч');
    }
}
