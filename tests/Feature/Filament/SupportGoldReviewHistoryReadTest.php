<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\SupportQuestionsGoldReview;
use App\Models\SupportQuestionClassification;
use App\Models\SupportQuestionReviewSample;
use App\Models\TelegramSupportAccount;
use App\Models\TelegramSupportChat;
use App\Models\TelegramSupportContact;
use App\Models\TelegramSupportMessage;
use App\Models\User;
use App\Services\SupportQuestions\QuestionMessageClassifier;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class SupportGoldReviewHistoryReadTest extends TestCase
{
    use RefreshDatabase;

    private const SYNTHETIC_QUESTION = 'Синтетическое сообщение для проверки списка';

    private const SYNTHETIC_PREDICTION = 'synthetic-prediction-marker';

    public function test_history_uses_one_count_query_for_ten_rows_without_reading_messages(): void
    {
        $manager = $this->manager();
        $classes = $this->classifications();
        $expected = [];
        for ($i = 1; $i <= 12; $i++) {
            $sample = $this->sample($i, SupportQuestionReviewSample::STATUS_COMPLETED);
            $total = $i === 12 ? 0 : 2;
            $labeled = $total === 0 ? 0 : $i % 3;
            for ($n = 0; $n < $total; $n++) {
                $item = $sample->items()->create([
                    'classification_id' => $classes[$n]->id,
                    'position' => $n + 1,
                    'population' => 'enquiry',
                    'predicted_primary' => self::SYNTHETIC_PREDICTION,
                ]);
                if ($n < $labeled) {
                    $item->label()->create([
                        'sample_id' => $sample->id,
                        'user_id' => $manager->id,
                        'gold_label' => 'A',
                    ]);
                }
            }
            $expected[] = [$sample->windowLabel(), $labeled.'/'.$total];
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(SupportQuestionsGoldReview::getUrl(panel: 'admin'))->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $response->assertDontSee(self::SYNTHETIC_QUESTION)->assertDontSee(self::SYNTHETIC_PREDICTION);
        $history = (new Crawler($response->getContent()))->filter('.sqw-table-wrap tbody tr');
        $this->assertSame(
            array_slice(array_reverse($expected), 0, 10),
            $history->each(fn (Crawler $row): array => [
                $row->filter('td:nth-child(1)')->text(),
                $row->filter('td:nth-child(3)')->text(),
            ]),
        );
        $this->assertStringContainsString('fixture-old устарела', $history->eq(0)->text());

        $normalized = collect($queries)
            ->pluck('query')
            ->map(fn (string $sql): string => strtolower(str_replace(['"', chr(96)], '', $sql)));
        $list = $normalized->filter(fn (string $sql): bool => str_contains(
            $sql, ' from support_question_review_samples order by id desc limit 10',
        ));
        $this->assertCount(1, $list);
        $this->assertStringContainsString(' as history_total', $list->sole());
        $this->assertStringContainsString(' as history_labeled', $list->sole());
        $this->assertFalse($normalized->contains(fn (string $sql): bool => str_starts_with($sql, 'select count(*) as aggregate from support_question_review_items')
            || str_starts_with($sql, 'select position from support_question_review_items')
            || str_contains($sql, ' from telegram_support_messages')));
    }

    public function test_active_review_still_shows_its_unlabeled_message_without_its_prediction(): void
    {
        $this->manager();
        $response = $this->get(SupportQuestionsGoldReview::getUrl(panel: 'admin'))->assertOk();
        $response->assertSee('Выборок ещё нет');

        $sample = $this->sample(1, SupportQuestionReviewSample::STATUS_OPEN);
        $sample->items()->create([
            'classification_id' => $this->classifications()[0]->id,
            'position' => 1,
            'population' => 'enquiry',
            'predicted_primary' => self::SYNTHETIC_PREDICTION,
        ]);

        $this->get(SupportQuestionsGoldReview::getUrl(panel: 'admin'))
            ->assertOk()
            ->assertSee(self::SYNTHETIC_QUESTION)
            ->assertDontSee(self::SYNTHETIC_PREDICTION)
            ->assertSee('Размечено 0 из 1');
    }

    private function manager(): User
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $manager = User::factory()->create(['role' => Roles::MANAGER]);
        $this->actingAs($manager);

        return $manager;
    }

    private function sample(int $n, string $status): SupportQuestionReviewSample
    {
        return SupportQuestionReviewSample::create([
            'window_from' => now()->setDate(2026, 1, $n)->toDateString(),
            'window_to' => now()->setDate(2026, 1, $n + 1)->toDateString(),
            'classifier_version' => $n === 12 ? 'fixture-old' : QuestionMessageClassifier::VERSION,
            'sample_size' => 50,
            'fingerprint' => str_pad((string) $n, 64, '0', STR_PAD_LEFT),
            'status' => $status,
        ]);
    }

    /** @return list<SupportQuestionClassification> */
    private function classifications(): array
    {
        return SupportQuestionClassification::withoutEvents(function (): array {
            $account = TelegramSupportAccount::create(['name' => 'fixture-gold-history', 'is_enabled' => false]);
            $chat = TelegramSupportChat::create(['telegram_chat_id' => 700_000_001, 'type' => 'private']);
            $contact = TelegramSupportContact::create([
                'telegram_user_id' => 700_000_002,
                'telegram_support_chat_id' => $chat->id,
            ]);

            return array_map(function (int $id) use ($account, $chat, $contact): SupportQuestionClassification {
                $message = TelegramSupportMessage::create([
                    'telegram_support_account_id' => $account->id,
                    'telegram_support_chat_id' => $chat->id,
                    'telegram_support_contact_id' => $contact->id,
                    'telegram_chat_id' => $chat->telegram_chat_id,
                    'telegram_message_id' => $id,
                    'direction' => 'incoming',
                    'text' => self::SYNTHETIC_QUESTION,
                    'sent_at' => now(),
                ]);

                return SupportQuestionClassification::create([
                    'telegram_support_message_id' => $message->id,
                    'classifier_version' => QuestionMessageClassifier::VERSION,
                    'population' => 'enquiry',
                    'is_question' => true,
                    'primary_category' => 'A',
                ]);
            }, [1, 2]);
        });
    }
}
