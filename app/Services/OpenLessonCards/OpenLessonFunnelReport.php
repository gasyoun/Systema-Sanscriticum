<?php

declare(strict_types=1);

namespace App\Services\OpenLessonCards;

use App\Models\BotSubscriber;

/**
 * Воронка @samskrte_bot в цифрах для админки: аудитория → нажали
 * «✍️ Участвовать» → подписались на канал (согласие) → заполнили анкету → лид.
 * Каждая ступень — подмножество предыдущей, считается по полям подписчика.
 */
class OpenLessonFunnelReport
{
    /**
     * @return array{steps: list<array{key: string, label: string, count: int, percent: ?int}>, audience: array{started: int, blocked: int}}
     */
    public function snapshot(): array
    {
        $counts = BotSubscriber::query()->toBase()
            ->selectRaw(<<<'SQL'
                COUNT(*) AS audience_count,
                COUNT(join_step) AS join_count,
                COUNT(consent_at) AS consent_count,
                COUNT(joined_at) AS joined_count,
                COUNT(lead_id) AS lead_count,
                COUNT(CASE WHEN source = ? THEN 1 END) AS started_count,
                COUNT(blocked_at) AS blocked_count
                SQL, [BotSubscriber::SOURCE_START])
            ->first();

        $steps = [
            'audience' => ['Аудитория бота', (int) $counts->audience_count],
            'join' => ['Нажали «Участвовать»', (int) $counts->join_count],
            'consent' => ['Подписались на канал', (int) $counts->consent_count],
            'joined' => ['Заполнили анкету', (int) $counts->joined_count],
            'lead' => ['Лид в CRM', (int) $counts->lead_count],
        ];

        $result = [];
        $previous = null;
        foreach ($steps as $key => [$label, $count]) {
            $result[] = [
                'key' => $key,
                'label' => $label,
                'count' => $count,
                'percent' => $previous === null ? null : ($previous > 0 ? (int) round($count * 100 / $previous) : 0),
            ];
            $previous = $count;
        }

        return [
            'steps' => $result,
            'audience' => ['started' => (int) $counts->started_count, 'blocked' => (int) $counts->blocked_count],
        ];
    }

    /** @return list<array{key: string, label: string, count: int, percent: ?int}> */
    public function steps(): array
    {
        return $this->snapshot()['steps'];
    }

    /** @return array{started: int, blocked: int} */
    public function audience(): array
    {
        return $this->snapshot()['audience'];
    }
}
