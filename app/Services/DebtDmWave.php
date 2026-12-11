<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\User;
use App\Services\Support\SupportReplyService;
use App\Support\MessagePlaceholders;

/**
 * Волна напоминаний должникам из личного аккаунта — расчётная половина.
 *
 * Что здесь НЕ делается и почему:
 *  - не ищется должник. Когорта приходит утверждённым файлом (см.
 *    config/debts_dm.php); аудит 11-12-2026 показал, что автоподбор тянет в
 *    рассылку ушедших, «сколько я должна» и служебные аккаунты;
 *  - не отправляется сообщение. MadelineProto живёт только в процессе
 *    `telegram-support:sync`, поэтому мы ставим pending-исходящее
 *    ({@see SupportReplyService::queueAutomatedDm}), а увозит его синк.
 *
 * Что здесь делается:
 *  - живая перепроверка долга перед постановкой в очередь. Пока когорту
 *    утверждали, человек мог оплатить; долг, которого уже нет, не превращается
 *    в напоминание;
 *  - рендер персонального текста (курс, блоки, сумма, ссылка);
 *  - журнал прогона в JSON: кто поставлен, кто пропущен и почему. Журнал —
 *    единственная защита от повторной отправки: планировщик зовёт команду
 *    ежечасно, и без него второй прогон повторил бы первый.
 */
class DebtDmWave
{
    /** Маркер источника в raw_payload.via — по нему видно, что это волна. */
    public const VIA = 'debts_dm_wave';

    public function __construct(private readonly StudentDebtsService $debts) {}

    public function statePath(?string $path = null): string
    {
        return $path ?? (string) config('debts_dm.state_path');
    }

    /** @return array<string, array{at:string, message_id:int|null, status:string}> */
    public function state(?string $path = null): array
    {
        $path = $this->statePath($path);
        if (! is_file($path)) {
            return [];
        }

        $raw = json_decode((string) file_get_contents($path), true);

        return is_array($raw) ? $raw : [];
    }

    /**
     * Утверждённая когорта: CSV с колонками uid и (необязательно) cid.
     * Строка без валидного uid игнорируется — это дешевле, чем падать на
     * хвостовой пустой строке.
     *
     * @return list<array{key:string, uid:int, cid:int|null}>
     */
    public function cohort(?string $path = null): array
    {
        $path ??= (string) config('debts_dm.cohort_path');
        if (! is_file($path)) {
            return [];
        }

        $fh = fopen($path, 'rb');
        if ($fh === false) {
            return [];
        }

        $header = fgetcsv($fh, 0, ',');
        if ($header === false) {
            fclose($fh);

            return [];
        }

        $cols = array_map(static fn ($h): string => mb_strtolower(trim((string) $h)), $header);
        $uidIdx = array_search('uid', $cols, true);
        $cidIdx = array_search('cid', $cols, true);

        if ($uidIdx === false) {
            fclose($fh);

            return [];
        }

        $rows = [];
        while (($line = fgetcsv($fh, 0, ',')) !== false) {
            $uid = (int) ($line[$uidIdx] ?? 0);
            if ($uid <= 0) {
                continue;
            }
            $cid = null;
            if ($cidIdx !== false) {
                $rawCid = trim((string) ($line[$cidIdx] ?? ''));
                if ($rawCid !== '' && (int) $rawCid > 0) {
                    $cid = (int) $rawCid;
                }
            }
            $rows[] = ['key' => $uid.':'.($cid ?? '*'), 'uid' => $uid, 'cid' => $cid];
        }
        fclose($fh);

        return $rows;
    }

    /**
     * Живой долг по паре. null — долга больше нет (оплатил / снят статусом).
     * Опора — StudentDebtsService::forUser, тот же расчёт, что видит студент в
     * кабинете, а не снапшот недельной давности.
     */
    public function liveDebt(User $user, ?int $courseId): ?object
    {
        foreach ($this->debts->forUser($user) as $debt) {
            if ($courseId !== null && (int) $debt->course_id !== $courseId) {
                continue;
            }
            if (! empty($debt->debt_block_numbers)) {
                return $debt;
            }
        }

        return null;
    }

    /** Персональный текст по живой строке долга. */
    public function render(User $user, object $debt): string
    {
        $course = $debt->course instanceof Course ? $debt->course : Course::find($debt->course_id);
        $blocks = array_values((array) $debt->debt_block_numbers);
        $first = $blocks === [] ? null : (int) $blocks[0];

        $replacements = MessagePlaceholders::forUser($user, $course, $first);
        $amount = $debt->debt_amount !== null ? (float) $debt->debt_amount : null;

        $replacements['{blocks}'] = (string) ($debt->debt_label ?: '—');
        $replacements['{amount}'] = $amount === null
            ? 'по тарифу блока'
            : (($debt->debt_amount_approximate ?? false) ? '≈ ' : '').number_format($amount, 0, '.', ' ').' ₽';
        $replacements['{link}'] = (string) config('debts_dm.link');

        return MessagePlaceholders::render((string) config('debts_dm.template'), $replacements);
    }

    /**
     * Один прогон: не больше $limit постановок в очередь.
     *
     * @return array{queued:int, skipped:int, rows:list<array<string, mixed>>}
     */
    public function run(bool $apply, int $limit, ?string $cohortPath = null): array
    {
        $state = $this->state();
        $statePath = $this->statePath();
        $stats = ['queued' => 0, 'skipped' => 0, 'rows' => []];
        $attempted = 0;

        foreach ($this->cohort($cohortPath) as $row) {
            if ($attempted >= $limit) {
                break;
            }

            // Уже в журнале — не трогаем, что бы там ни было (queued/paid).
            if (isset($state[$row['key']])) {
                $stats['skipped']++;

                continue;
            }

            $user = User::find($row['uid']);
            if (! $user) {
                $stats['skipped']++;
                $stats['rows'][] = ['uid' => $row['uid'], 'status' => 'no_user'];

                continue;
            }

            $debt = $this->liveDebt($user, $row['cid']);
            if ($debt === null) {
                $stats['skipped']++;
                $stats['rows'][] = ['uid' => $row['uid'], 'status' => 'paid'];
                $state[$row['key']] = ['at' => now()->toIso8601String(), 'message_id' => null, 'status' => 'paid'];
                $this->persist($state, $statePath);

                continue;
            }

            $text = $this->render($user, $debt);

            if (! $apply) {
                $attempted++;
                $stats['rows'][] = [
                    'uid' => $row['uid'],
                    'status' => 'would_send',
                    'blocks' => (string) ($debt->debt_label ?: '—'),
                    'amount' => $debt->debt_amount !== null ? (string) number_format((float) $debt->debt_amount, 0, '.', ' ') : '—',
                    'text' => $text,
                ];

                continue;
            }

            $message = app(SupportReplyService::class)->queueAutomatedDm($user, $text, self::VIA);
            if ($message === null) {
                $stats['rows'][] = ['uid' => $row['uid'], 'status' => 'no_chat'];

                continue;
            }

            $attempted++;
            $stats['queued']++;
            $state[$row['key']] = [
                'at' => now()->toIso8601String(),
                'message_id' => (int) $message->id,
                'status' => 'queued',
            ];
            $this->persist($state, $statePath);
            $stats['rows'][] = [
                'uid' => $row['uid'],
                'status' => 'queued',
                'blocks' => (string) ($debt->debt_label ?: '—'),
                'amount' => $debt->debt_amount !== null ? (string) number_format((float) $debt->debt_amount, 0, '.', ' ') : '—',
            ];
        }

        return $stats;
    }

    /** @param array<string, array{at:string, message_id:int|null, status:string}> $state */
    private function persist(array $state, string $path): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents(
            $path,
            json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        );
    }
}
