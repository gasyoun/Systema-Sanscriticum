<?php

declare(strict_types=1);

namespace App\Services;

use App\Filament\Pages\Debtors;
use App\Models\Course;
use App\Models\Tariff;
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
     * Необязательная колонка mode: `cabinet` (по умолчанию) — долг на идущем
     * курсе, ссылка в кабинет; `checkout` — долг на завершённом курсе, кабинет
     * его не покажет, поэтому ссылки ведут прямо на оплату блока по тарифу.
     *
     * @return list<array{key:string, uid:int, cid:int|null, mode:string}>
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
        $modeIdx = array_search('mode', $cols, true);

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
            $mode = 'cabinet';
            if ($modeIdx !== false && strtolower(trim((string) ($line[$modeIdx] ?? ''))) === 'checkout') {
                $mode = 'checkout';
            }
            $rows[] = ['key' => $uid.':'.($cid ?? '*'), 'uid' => $uid, 'cid' => $cid, 'mode' => $mode];
        }
        fclose($fh);

        return $rows;
    }

    /**
     * Живые долги студента (по строке на курс). Пустой массив — долга больше
     * нет (оплатил / снят статусом).
     *
     * Опора — StudentDebtsService::forUser, тот же расчёт, что видит студент в
     * кабинете, а не снапшот недельной давности. $courseId = null означает
     * «все курсы»: человек с двумя долгами получает ОДНО сообщение с общей
     * суммой, а не два подряд — иначе волна читается как спам.
     *
     * @return list<object>
     */
    public function liveDebts(User $user, ?int $courseId): array
    {
        $debts = [];

        foreach ($this->debts->forUser($user) as $debt) {
            if ($courseId !== null && (int) $debt->course_id !== $courseId) {
                continue;
            }
            if (empty($debt->debt_block_numbers)) {
                continue;
            }
            $debts[] = $debt;
        }

        return $debts;
    }

    /**
     * Персональный текст по живым строкам долга.
     *
     * {debts} — строка вида ««Курс А» — блоки №5–7», по одной на курс.
     * {amount} — сумма по всем перечисленным курсам; «≈», если хотя бы один
     * блок посчитан по средней цене (точного тарифа нет).
     * {course} и {blocks} остаются для одно-курсовых шаблонов.
     *
     * @param  list<object>  $debts
     */
    public function render(User $user, array $debts): string
    {
        if ($debts === []) {
            return '';
        }

        $lines = [];
        $total = 0.0;
        $approximate = false;
        $firstCourse = null;
        $firstBlock = null;

        foreach ($debts as $debt) {
            $course = $debt->course instanceof Course ? $debt->course : Course::find($debt->course_id);
            if ($firstCourse === null) {
                $firstCourse = $course;
            }

            $blocks = array_values((array) $debt->debt_block_numbers);
            if ($firstBlock === null && $blocks !== []) {
                $firstBlock = (int) $blocks[0];
            }

            $label = (string) ($debt->debt_label ?: '—');
            $lines[] = '«'.($course?->title ?? 'курс').'» — блоки '.$label;

            if ($debt->debt_amount !== null) {
                $total += (float) $debt->debt_amount;
            }
            if ($debt->debt_amount_approximate ?? false) {
                $approximate = true;
            }
        }

        $replacements = MessagePlaceholders::forUser($user, $firstCourse, $firstBlock);
        $replacements['{debts}'] = implode("\n", array_map(static fn (string $l): string => '• '.$l, $lines));
        $replacements['{blocks}'] = (string) ($debts[0]->debt_label ?: '—');
        $replacements['{amount}'] = $total > 0
            ? ($approximate ? '≈ ' : '').number_format($total, 0, '.', ' ').' ₽'
            : 'по тарифу блока';
        $replacements['{link}'] = (string) config('debts_dm.link');

        return MessagePlaceholders::render((string) config('debts_dm.template'), $replacements);
    }

    /**
     * Долги по завершённым курсам: админский расчёт (`DebtorsReport`), потому
     * что кабинет такие курсы не показывает — у них нет текущего блока, и
     * `StudentDebtsService` честно возвращает пусто. Ссылка на блок берётся из
     * активного тарифа: публичный `/checkout/{tariff}` работает без входа.
     *
     * Блок без активного тарифа НЕ выдумываем: возвращаем missing, строка
     * уходит в журнал как `no_tariff`, человеку ничего не уходит.
     *
     * @return array{items: list<array{cid:int, course:string, block:int, price:float, url:string}>, missing: list<int>}
     */
    public function checkoutItems(User $user, ?int $courseId): array
    {
        $report = app(DebtorsReport::class)->forYears([]);
        $rows = $report->query()->where('id', $user->id)->get();

        $items = [];
        $missing = [];

        foreach ($rows as $row) {
            $cid = (int) $row->course_id;
            if ($courseId !== null && $cid !== $courseId) {
                continue;
            }

            $blocks = Debtors::debtBlocks((int) $user->id, $cid, (int) $row->ref_block_number, []);
            if ($blocks === []) {
                continue;
            }

            $course = Course::find($cid);

            foreach ($blocks as $block) {
                $tariff = Tariff::query()
                    ->where('course_id', $cid)
                    ->where('block_number', (int) $block)
                    ->where('is_active', true)
                    ->orderBy('price')
                    ->first();

                if ($tariff === null) {
                    $missing[] = (int) $block;

                    continue;
                }

                $items[] = [
                    'cid' => $cid,
                    'course' => $course?->title ?? 'курс',
                    'block' => (int) $block,
                    'price' => (float) $tariff->price,
                    'url' => url('/checkout/'.$tariff->id),
                ];
            }
        }

        return ['items' => $items, 'missing' => $missing];
    }

    /**
     * Текст для завершённого курса. До трёх блоков перечисляем каждый со своей
     * ссылкой; больше — сумма и первый блок, остальное в переписке: десять
     * ссылок в одном сообщении читаются как спам.
     *
     * @param  list<array{cid:int, course:string, block:int, price:float, url:string}>  $items
     */
    public function renderCheckout(User $user, array $items): string
    {
        $total = array_sum(array_map(static fn (array $i): float => $i['price'], $items));
        $shown = count($items) <= 3 ? $items : [$items[0]];

        $debts = implode("\n", array_map(
            static fn (array $i): string => '«'.$i['course'].'», блок №'.$i['block']
                .' — '.number_format($i['price'], 0, '.', ' ').' ₽: '.$i['url'],
            $shown,
        ));

        $replacements = MessagePlaceholders::forUser($user, null, null);
        $replacements['{debts}'] = $debts;
        $replacements['{amount}'] = number_format($total, 0, '.', ' ').' ₽';
        $replacements['{blocks}'] = (string) count($items);
        $replacements['{link}'] = $items[0]['url'];

        return MessagePlaceholders::render((string) config('debts_dm.closed_template'), $replacements);
    }

    /**
     * Что именно уйдёт человеку: текст, блоки, сумма — или причина, почему
     * ничего не уйдёт (`no_debt` / `no_tariff`).
     *
     * @param  array{key:string, uid:int, cid:int|null, mode:string}  $row
     * @return array{status:string, text?:string, blocks?:string, amount?:string}
     */
    private function prepare(User $user, array $row): array
    {
        if (($row['mode'] ?? 'cabinet') === 'checkout') {
            $res = $this->checkoutItems($user, $row['cid']);

            if ($res['missing'] !== []) {
                return ['status' => 'no_tariff'];
            }
            if ($res['items'] === []) {
                return ['status' => 'no_debt'];
            }

            $total = array_sum(array_map(static fn (array $i): float => $i['price'], $res['items']));

            return [
                'status' => 'ready',
                'text' => $this->renderCheckout($user, $res['items']),
                'blocks' => implode(',', array_map(static fn (array $i): string => (string) $i['block'], $res['items'])),
                'amount' => number_format($total, 0, '.', ' '),
            ];
        }

        $debts = $this->liveDebts($user, $row['cid']);
        if ($debts === []) {
            return ['status' => 'no_debt'];
        }

        $total = 0.0;
        $approximate = false;
        foreach ($debts as $d) {
            if ($d->debt_amount !== null) {
                $total += (float) $d->debt_amount;
            }
            if ($d->debt_amount_approximate ?? false) {
                $approximate = true;
            }
        }

        return [
            'status' => 'ready',
            'text' => $this->render($user, $debts),
            'blocks' => implode(', ', array_map(
                static fn (object $d): string => (string) ($d->debt_label ?: '—'),
                $debts,
            )),
            'amount' => $total > 0
                ? ($approximate ? '≈ ' : '').number_format($total, 0, '.', ' ')
                : '—',
        ];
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

            $prepared = $this->prepare($user, $row);
            if ($prepared['status'] !== 'ready') {
                $stats['skipped']++;
                $stats['rows'][] = ['uid' => $row['uid'], 'status' => $prepared['status']];
                $state[$row['key']] = [
                    'at' => now()->toIso8601String(),
                    'message_id' => null,
                    'status' => $prepared['status'],
                ];
                $this->persist($state, $statePath);

                continue;
            }

            $text = $prepared['text'];
            $blocksLabel = $prepared['blocks'];
            $amountLabel = $prepared['amount'];

            if (! $apply) {
                $attempted++;
                $stats['rows'][] = [
                    'uid' => $row['uid'],
                    'status' => 'would_send',
                    'blocks' => $blocksLabel,
                    'amount' => $amountLabel,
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
                'blocks' => $blocksLabel,
                'amount' => $amountLabel,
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
