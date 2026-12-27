<?php

namespace App\Filament\Pages;

use App\Filament\Clusters\TelegramSupport;
use App\Models\SupportQuestionClassification;
use App\Models\SupportQuestionWeeklySnapshot;
use App\Services\SupportQuestions\QuestionMessageClassifier;
use App\Services\SupportQuestions\WeeklyQuestionAnalytics;
use App\Support\RoleGate;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

/**
 * H5709 — недельный дашборд студенческих вопросов Telegram.
 *
 * Показывает последний снапшот (и историю последних недель): популяции с
 * явными знаменателями, категории с счётчиками, тренды. Сравнения и
 * проценты изменения — только между окнами одной версии классификатора,
 * одного определения студента и без неполных окон (иначе подавлены).
 * Внутренняя штабная переписка (июльский legacy-корпус) — отдельный блок,
 * никогда не смешивается с прямыми студенческими вопросами.
 */
class SupportQuestionsWeekly extends Page
{
    protected static ?string $cluster = TelegramSupport::class;

    protected static ?string $navigationIcon = 'heroicon-o-question-mark-circle';

    protected static ?string $navigationLabel = 'Вопросы по неделям';

    protected static ?int $navigationSort = 12;

    protected static ?string $title = 'Недельные вопросы студентов';

    protected static ?string $slug = 'support-questions-weekly';

    protected static string $view = 'filament.pages.support-questions-weekly';

    /** @var Collection<int, SupportQuestionWeeklySnapshot>|null */
    private ?Collection $snapshotsMemo = null;

    public static function canAccess(): bool
    {
        return RoleGate::supportStaff();
    }

    /** @return Collection<int, SupportQuestionWeeklySnapshot> */
    private function snapshots(): Collection
    {
        return $this->snapshotsMemo ??= app(WeeklyQuestionAnalytics::class)->recentSnapshots(6);
    }

    /**
     * Последний снапшот для сводки.
     *
     * @return array<string, mixed>|null
     */
    public function getLatestProperty(): ?array
    {
        $snapshot = $this->snapshots()->first();

        if ($snapshot === null) {
            return null;
        }

        return [
            'week_start' => (string) $snapshot->week_start,
            'payload' => $snapshot->payload,
            'is_incomplete' => $snapshot->is_incomplete,
            'incompleteness_reason' => $snapshot->incompleteness_reason,
        ];
    }

    /**
     * История для трендов (от старой к новой) с теми же охранными правилами.
     *
     * @return list<array{week: string, external: int, by_category: array<string, int>, complete: bool}>
     */
    public function getHistoryProperty(): array
    {
        $snapshots = $this->snapshots()
            ->reverse()
            ->values();

        $rows = [];
        foreach ($snapshots as $snapshot) {
            $payload = $snapshot->payload;
            $student = $payload['populations'][SupportQuestionClassification::POPULATION_STUDENT]['by_category'] ?? [];
            $enquiry = $payload['populations'][SupportQuestionClassification::POPULATION_ENQUIRY]['by_category'] ?? [];
            $byCategory = [];
            foreach (QuestionMessageClassifier::CATEGORY_ORDER as $category) {
                $byCategory[$category] = ($student[$category] ?? 0) + ($enquiry[$category] ?? 0);
            }
            $rows[] = [
                'week' => CarbonImmutable::parse((string) $snapshot->week_start)->format('d.m'),
                'external' => $payload['totals']['external_questions'] ?? 0,
                'by_category' => $byCategory,
                'complete' => ! $snapshot->is_incomplete,
            ];
        }

        return $rows;
    }

    /**
     * Δ к предыдущей неделе — null (подавлено) на нулевых знаменателях и
     * несовместимых окнах.
     *
     * @return array<string, mixed>|null
     */
    public function getComparisonProperty(): ?array
    {
        $snapshots = $this->snapshots();
        if ($snapshots->count() < 2) {
            return null;
        }

        $current = $snapshots[0];
        $previous = $snapshots
            ->filter(fn ($s): bool => (string) $s->week_start < (string) $current->week_start)
            ->first();
        if ($previous === null) {
            return null;
        }

        $ready = WeeklyQuestionAnalytics::comparisonReady(
            array_merge($current->payload, ['is_incomplete' => $current->is_incomplete]),
            array_merge($previous->payload, ['is_incomplete' => $previous->is_incomplete]),
        );

        $deltas = [];
        if ($ready['ready']) {
            foreach ([SupportQuestionClassification::POPULATION_STUDENT, SupportQuestionClassification::POPULATION_ENQUIRY] as $population) {
                $nowCategories = $current->payload['populations'][$population]['by_category'] ?? [];
                $previousCategories = $previous->payload['populations'][$population]['by_category'] ?? [];

                foreach (QuestionMessageClassifier::CATEGORY_ORDER as $category) {
                    $now = $nowCategories[$category] ?? 0;
                    $before = $previousCategories[$category] ?? 0;
                    $deltas[$population][$category] = [
                        'now' => $now,
                        'before' => $before,
                        'change' => $now - $before,
                        'pct' => $before > 0 ? round(($now - $before) / $before * 100) : null,
                    ];
                }
            }
        }

        return [
            'ready' => $ready['ready'],
            'reason' => $ready['reason'],
            'previous_week' => (string) $previous->week_start,
            'deltas' => $deltas,
        ];
    }
}
