<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Clusters\TelegramSupport;
use App\Models\SupportAiReplyEvent;
use App\Models\SupportDailyRollup;
use App\Models\TelegramSupportAccount;
use App\Models\TelegramSupportMessage;
use App\Support\RoleGate;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Дашборд наблюдаемости поддержки (W3.3, H597 + H763 follow-up): здоровье
 * userbot-сессий, лаг синка, доля успешной доставки исходящих, объём и
 * (с H763) оценка расхода обращений к LLM. Read-only поверх существующих
 * агрегатов — никакой новой логики записи. За рубильником
 * features.support_observability по образцу attendance_dashboard.
 */
class SupportObservability extends Page
{
    /** Окно всех метрик, дней назад от сегодня. */
    private const WINDOW_DAYS = 14;

    protected static ?string $cluster = TelegramSupport::class;

    protected static ?string $navigationIcon = 'heroicon-o-signal';

    protected static ?string $navigationLabel = 'Наблюдаемость';

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationGroup = 'Пользователи';

    protected static ?string $title = 'Наблюдаемость поддержки';

    protected static ?string $slug = 'support-observability';

    protected static string $view = 'filament.pages.support-observability';

    /** Инфраструктурный дашборд — только админ (+ супер-админ через RoleGate). */
    public static function canAccess(): bool
    {
        if (! config('features.support_observability')) {
            return false;
        }

        return RoleGate::adminOnly();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function windowDays(): int
    {
        return self::WINDOW_DAYS;
    }

    /**
     * @return array{
     *     accounts: Collection,
     *     delivery: array{outgoing_total: int, tracked: int, delivered: int, pending: int, rate: float|null},
     *     rollup: array{conversations: int, unanswered: int, unanswered_share: float|null, avg_first_response_seconds: int|null, incoming: int, outgoing: int, unresolved_after_hours: int, by_channel: array<string, array<string, mixed>>},
     *     llm: array{total: int, by_type: Collection, spend_usd: float|null, priced_events: int}
     * }
     */
    public function report(): array
    {
        $from = now()->subDays(self::WINDOW_DAYS);

        return [
            'accounts' => $this->accounts(),
            'delivery' => $this->delivery($from),
            'rollup' => $this->rollup($from),
            'llm' => $this->llm($from),
        ];
    }

    /** Здоровье сессий: включённость, последний успешный синк, лаг, последняя ошибка. */
    private function accounts(): Collection
    {
        $staleAfterMinutes = (int) config('services.telegram_support.stale_after_minutes', 15);

        return TelegramSupportAccount::query()
            ->orderBy('name')
            ->get()
            ->map(fn (TelegramSupportAccount $account): array => [
                'account' => $account,
                'lag_minutes' => $account->last_successful_sync_at
                    ? (int) $account->last_successful_sync_at->diffInMinutes(now())
                    : null,
                'is_stale' => $account->is_enabled
                    && (! $account->last_successful_sync_at
                        || $account->last_successful_sync_at->lt(now()->subMinutes($staleAfterMinutes))),
            ]);
    }

    /**
     * Доставка: исходящие за окно; из прошедших путь helpdesk-ответа
     * (raw_payload с ключом pending_delivery, см. SupportReplyService /
     * DeliverSupportReply) — сколько реально ушло, сколько зависло.
     *
     * @return array{outgoing_total: int, tracked: int, delivered: int, pending: int, rate: float|null}
     */
    private function delivery(Carbon $from): array
    {
        $outgoing = TelegramSupportMessage::query()
            ->where('direction', 'outgoing')
            ->where('sent_at', '>=', $from)
            ->get(['id', 'raw_payload', 'sent_at']);

        $tracked = $outgoing->filter(
            fn (TelegramSupportMessage $message): bool => array_key_exists('pending_delivery', $message->raw_payload ?? []),
        );
        $pending = $tracked->filter(
            fn (TelegramSupportMessage $message): bool => (bool) ($message->raw_payload['pending_delivery'] ?? false),
        );
        $delivered = $tracked->count() - $pending->count();

        return [
            'outgoing_total' => $outgoing->count(),
            'tracked' => $tracked->count(),
            'delivered' => $delivered,
            'pending' => $pending->count(),
            'rate' => $tracked->isNotEmpty() ? round($delivered / $tracked->count() * 100, 1) : null,
        ];
    }

    /**
     * Сводка разговоров за окно из готовых дневных агрегатов.
     *
     * С H1837 (S10) — по ОБОИМ каналам: верхние числа суммарные, плюс разбивка
     * `by_channel` в том же формате. Пока features.support_web_rollups=false
     * веб-строк нет и все числа совпадают с прежним TG-only поведением.
     *
     * @return array{conversations: int, unanswered: int, unanswered_share: float|null, avg_first_response_seconds: int|null, incoming: int, outgoing: int, unresolved_after_hours: int, by_channel: array<string, array<string, mixed>>}
     */
    private function rollup(Carbon $from): array
    {
        $channels = SupportDailyRollup::query()
            ->whereDate('conversation_date', '>=', $from->toDateString())
            ->selectRaw('MIN(channel) AS channel, COUNT(*) AS conversations')
            ->selectRaw('SUM(CASE WHEN is_unanswered <> 0 THEN 1 ELSE 0 END) AS unanswered')
            ->selectRaw('SUM(CASE WHEN unresolved_after_hours <> 0 THEN 1 ELSE 0 END) AS unresolved_after_hours')
            ->selectRaw('SUM(incoming_count) AS incoming, SUM(outgoing_count) AS outgoing')
            ->selectRaw('COUNT(first_response_seconds) AS response_count')
            ->selectRaw('COALESCE(SUM(first_response_seconds), 0) AS response_sum')
            // Keep the exact channel keys, including on case-insensitive database collations.
            ->groupByRaw('HEX(channel)')
            ->orderByRaw('MIN(id)')
            ->toBase()
            ->get();

        $totals = (object) [
            'conversations' => $channels->sum('conversations'),
            'unanswered' => $channels->sum('unanswered'),
            'incoming' => $channels->sum('incoming'),
            'outgoing' => $channels->sum('outgoing'),
            'unresolved_after_hours' => $channels->sum('unresolved_after_hours'),
            'response_count' => $channels->sum('response_count'),
            'response_sum' => $channels->sum('response_sum'),
        ];

        return $this->rollupMetrics($totals) + [
            'by_channel' => $channels
                ->mapWithKeys(fn (object $channel): array => [$channel->channel => $this->rollupMetrics($channel)])
                ->all(),
        ];
    }

    /**
     * @return array{conversations: int, unanswered: int, unanswered_share: float|null, avg_first_response_seconds: int|null, incoming: int, outgoing: int, unresolved_after_hours: int}
     */
    private function rollupMetrics(object $counts): array
    {
        $conversations = (int) $counts->conversations;
        $unanswered = (int) $counts->unanswered;
        $responses = (int) $counts->response_count;

        return [
            'conversations' => $conversations,
            'unanswered' => $unanswered,
            'unanswered_share' => $conversations > 0
                ? round($unanswered / $conversations * 100, 1)
                : null,
            'avg_first_response_seconds' => $responses > 0
                ? (int) round($counts->response_sum / $responses)
                : null,
            'incoming' => (int) $counts->incoming,
            'outgoing' => (int) $counts->outgoing,
            'unresolved_after_hours' => (int) $counts->unresolved_after_hours,
        ];
    }

    /**
     * Расход LLM: события ИИ-журнала за окно по типам, плюс оценка стоимости
     * (H763) из usage/model в meta — доступна только для событий, записанных
     * ПОСЛЕ H763 (более ранние события журнала usage не хранили, честно дают
     * null, а не 0). Модели без прайса в config('services.openrouter.pricing')
     * попадают в priced_events как non-priced, а не молча считаются нулём.
     *
     * @return array{total: int, by_type: Collection, spend_usd: float|null, priced_events: int}
     */
    private function llm(Carbon $from): array
    {
        $events = SupportAiReplyEvent::query()
            ->where('created_at', '>=', $from)
            ->get(['id', 'event_type', 'meta']);

        $byType = $events
            ->groupBy('event_type')
            ->map(fn ($rows): int => $rows->count())
            ->sortDesc();

        $pricing = config('services.openrouter.pricing', []);
        $pricedEvents = 0;
        $spend = null;

        foreach ($events as $event) {
            $usage = $event->meta['usage'] ?? null;
            $model = $event->meta['model'] ?? null;
            if (! $usage || ! $model || ! isset($pricing[$model])) {
                continue;
            }

            $rate = $pricing[$model];
            $eventCost = ($usage['prompt_tokens'] / 1_000_000) * $rate['prompt_per_1m']
                + ($usage['completion_tokens'] / 1_000_000) * $rate['completion_per_1m'];

            $spend = ($spend ?? 0.0) + $eventCost;
            $pricedEvents++;
        }

        return [
            'total' => (int) $byType->sum(),
            'by_type' => $byType,
            'spend_usd' => $spend !== null ? round($spend, 4) : null,
            'priced_events' => $pricedEvents,
        ];
    }
}
