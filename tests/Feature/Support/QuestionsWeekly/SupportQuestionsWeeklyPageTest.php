<?php

declare(strict_types=1);

namespace Tests\Feature\Support\QuestionsWeekly;

use App\Models\SupportQuestionWeeklySnapshot;
use App\Models\User;
use App\Services\SupportQuestions\QuestionMessageClassifier;
use App\Services\SupportQuestions\WeeklyQuestionAnalytics;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * H5709 — дашборд недельных вопросов: авторизованная зона кластера
 * Telegram-support; преподавателю вход закрыт; пустое состояние и снапшот
 * рендерятся без сырых текстов.
 */
class SupportQuestionsWeeklyPageTest extends TestCase
{
    use RefreshDatabase;

    private function snapshotPayload(): array
    {
        return [
            'window' => ['from' => '2026-09-28', 'to' => '2026-10-05', 'week_start' => '2026-09-28', 'days' => 7],
            'classifier_version' => QuestionMessageClassifier::VERSION,
            'student_definition' => 'active_group_membership_or_paid_payment',
            'populations' => [
                'student' => [
                    'incoming' => 10,
                    'questions' => 6,
                    'by_category' => ['D' => 3, 'A' => 2, 'B' => 1],
                    'unclassified' => 0,
                    'unclassified_share' => 0.0,
                    'question_share' => 0.6,
                    'unique_questioners' => 4,
                ],
                'enquiry' => [
                    'incoming' => 5,
                    'questions' => 3,
                    'by_category' => ['D' => 2, 'C' => 1],
                    'unclassified' => 0,
                    'unclassified_share' => 0.0,
                    'question_share' => 0.6,
                    'unique_questioners' => 3,
                ],
                'staff_internal' => [
                    'incoming' => 40,
                    'questions' => 20,
                    'by_category' => [],
                    'unclassified' => 0,
                    'unclassified_share' => 0.0,
                    'question_share' => 0.5,
                    'unique_questioners' => 5,
                ],
                'unknown' => [
                    'incoming' => 2,
                    'questions' => 1,
                    'by_category' => [],
                    'unclassified' => 0,
                    'unclassified_share' => 0.0,
                    'question_share' => 0.5,
                    'unique_questioners' => 1,
                ],
            ],
            'totals' => ['incoming' => 57, 'outgoing_excluded' => 30, 'external_questions' => 9],
            'activity' => [
                'definition' => 'confirmed_students_with_lesson_in_window',
                'active_students' => 12,
                'questions_per_100_active' => 50.0,
            ],
            'reconciliation' => [
                'incoming_total' => 57,
                'questions' => 30,
                'not_questions' => 25,
                'excluded' => ['service_message' => 2, 'bot' => 0, 'duplicate_import' => 0],
                'sum_check' => true,
            ],
            'coverage' => [
                'days_with_incoming' => 7,
                'days_in_window' => 7,
                'chats_active' => 20,
                'private_chats' => 15,
                'groups' => 5,
                'sync' => [
                    'account_present' => true,
                    'last_synced_at' => '2026-10-02T20:45:00+03:00',
                    'has_error' => false,
                    'stale_after_minutes' => 15,
                    'fresh' => true,
                ],
            ],
            'generated_at' => '2026-10-02T20:45:00+03:00',
        ];
    }

    public function test_admin_sees_page_and_snapshot_without_raw_texts(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        SupportQuestionWeeklySnapshot::create([
            'week_start' => '2026-09-28',
            'classifier_version' => QuestionMessageClassifier::VERSION,
            'payload' => $this->snapshotPayload(),
            'is_incomplete' => false,
        ]);

        $response = $this->actingAs($admin)
            ->get('/admin/telegram-support/support-questions-weekly');

        $response->assertOk();
        $this->assertStringContainsString('Недельные вопросы студентов', (string) $response->getContent());
    }

    public function test_comparison_deltas_belong_to_each_population_and_are_hidden_for_incomplete_windows(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $previous = $this->snapshotPayload();
        $previous['window'] = ['from' => '2026-09-21', 'to' => '2026-09-28', 'week_start' => '2026-09-21', 'days' => 7];
        $previous['coverage_version'] = 2;
        $previous['coverage']['source_scope'] = ['fingerprint' => 'synthetic-scope'];
        $previous['populations']['student']['by_category'] = ['D' => 2, 'A' => 2];
        $previous['populations']['enquiry']['by_category'] = ['D' => 3];
        $current = $this->snapshotPayload();
        $current['coverage_version'] = 2;
        $current['coverage']['source_scope'] = ['fingerprint' => 'synthetic-scope'];
        $current['populations']['student']['by_category'] = ['D' => 5, 'B' => 1];
        $current['populations']['enquiry']['by_category'] = ['D' => 1, 'C' => 1];
        SupportQuestionWeeklySnapshot::create([
            'week_start' => '2026-09-21', 'classifier_version' => QuestionMessageClassifier::VERSION,
            'payload' => $previous, 'is_incomplete' => false,
        ]);
        $latest = SupportQuestionWeeklySnapshot::create([
            'week_start' => '2026-09-28', 'classifier_version' => QuestionMessageClassifier::VERSION,
            'payload' => $current, 'is_incomplete' => false,
        ]);

        $url = '/admin/telegram-support/support-questions-weekly';
        $page = new Crawler($this->actingAs($admin)->get($url)->assertOk()->getContent());
        $student = $page->filterXPath('//div[normalize-space(.)="Подтверждённые студенты"]/parent::div//table');
        $enquiry = $page->filterXPath('//div[normalize-space(.)="Незалинкованные обращения"]/parent::div//table');
        $this->assertCount(1, $student);
        $this->assertCount(1, $enquiry);
        $this->assertSame(['5', '+3 (+150%)'], $student->filterXPath('.//tr[td[starts-with(normalize-space(.),"D ·")]]/td[position()>1]')->each(fn ($td) => $td->text()));
        $this->assertSame(['1', '-2 (-67%)'], $enquiry->filterXPath('.//tr[td[starts-with(normalize-space(.),"D ·")]]/td[position()>1]')->each(fn ($td) => $td->text()));
        $this->assertSame(['0', '-2 (-100%)'], $student->filterXPath('.//tr[td[starts-with(normalize-space(.),"A ·")]]/td[position()>1]')->each(fn ($td) => $td->text()));
        $this->assertSame(['1', '+1'], $student->filterXPath('.//tr[td[starts-with(normalize-space(.),"B ·")]]/td[position()>1]')->each(fn ($td) => $td->text()));

        $latest->update(['is_incomplete' => true, 'incompleteness_reason' => 'synthetic incomplete']);
        $this->get($url)->assertOk()->assertSee('Изменения подавлены')->assertDontSee('Δ пред. нед.');
        $latest->update(['is_incomplete' => false, 'payload' => array_replace($current, ['coverage_version' => 3])]);
        $this->get($url)->assertOk()->assertSee('Изменения подавлены')->assertDontSee('Δ пред. нед.');
    }

    public function test_summary_comparison_and_six_week_history_share_one_snapshot_read(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $manager = User::factory()->create(['role' => 'manager']);
        $lastWeek = CarbonImmutable::parse('2026-09-28');

        foreach (range(-1, 6) as $offset) {
            $week = $lastWeek->subWeeks($offset);
            $payload = $this->snapshotPayload();
            $payload['window']['from'] = $payload['window']['week_start'] = $week->toDateString();
            $payload['window']['to'] = $week->addWeek()->toDateString();
            $payload['classifier_version'] = $offset === -1 ? 'other-test-version' : QuestionMessageClassifier::VERSION;
            $payload['coverage_version'] = WeeklyQuestionAnalytics::COVERAGE_VERSION;
            $payload['coverage']['source_scope'] = ['fingerprint' => 'synthetic-scope'];

            SupportQuestionWeeklySnapshot::create([
                'week_start' => $week->toDateString(),
                'classifier_version' => $payload['classifier_version'],
                'payload' => $payload,
            ]);
        }

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $response = $this->actingAs($manager)->get('/admin/telegram-support/support-questions-weekly');
            $snapshotReads = preg_grep(
                '/^\s*select\b.*\bfrom\s+["\x60]?support_question_weekly_snapshots\b/is',
                array_column(DB::getQueryLog(), 'query'),
            );
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $response->assertOk()
            ->assertSee('Неделя 28.09.2026')
            ->assertSee('Против недели 2026-09-21')
            ->assertDontSee('other-test-version');

        $page = new Crawler($response->getContent());
        $weeks = $page->filterXPath(
            '//div[normalize-space(.)="Тренды (внешние вопросы по неделям)"]/parent::div//tbody/tr/td[1]',
        )->each(fn (Crawler $cell): string => $cell->text());
        $this->assertSame(['24.08', '31.08', '07.09', '14.09', '21.09', '28.09'], $weeks);
        $this->assertCount(1, $snapshotReads);

        Queue::assertNothingPushed();
    }

    public function test_teacher_is_denied(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);

        $response = $this->actingAs($teacher)
            ->get('/admin/telegram-support/support-questions-weekly');

        $response->assertForbidden();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/admin/telegram-support/support-questions-weekly')
            ->assertRedirect('/admin/login');
    }

    public function test_empty_state_renders(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($admin)
            ->get('/admin/telegram-support/support-questions-weekly')
            ->assertOk()
            ->assertSee('Снапшотов ещё нет', false);
    }
}
