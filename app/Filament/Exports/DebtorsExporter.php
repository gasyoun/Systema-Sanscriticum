<?php

declare(strict_types=1);

namespace App\Filament\Exports;

use App\Filament\Pages\Debtors;
use App\Models\CourseBlock;
use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\User;
use App\Services\DebtorsReport;
use App\Support\FormulaGuard;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

class DebtorsExporter extends Exporter
{
    protected static ?string $model = User::class;

    /** @var array<string, array<string, CourseBlock>>  yearSig => (course:number => CourseBlock) */
    private static array $blocksLookup = [];

    /** @var array<int, string>|null */
    private static ?array $courseTitles = null;

    /** @var array<string, array{amount:?float, missing:int}>  ключ "{id}:{course}:{yearSig}" */
    private static array $debtAmountCache = [];

    /** @var array<string, PaymentPromise|null> */
    private static array $promiseCache = [];

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')->label('ID студента')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('name')->label('Имя')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('email')->label('Email')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('phone')->label('Телефон')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('course_title')
                ->label('Курс')
                ->state(fn (User $r): string => self::courseTitles()[$r->course_id] ?? '')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('ref_block_number')->label('№ блока')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('block_starts_at')
                ->label('Начало блока')
                ->state(fn (User $r, array $options): ?string => self::block($r, $options['years'] ?? [])?->starts_at?->format('d.m.Y'))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('block_ends_at')
                ->label('Конец блока')
                ->state(fn (User $r, array $options): ?string => self::block($r, $options['years'] ?? [])?->ends_at?->format('d.m.Y'))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('debt_type')
                ->label('Тип долга')
                ->formatStateUsing(fn (?string $state): mixed => FormulaGuard::exportState(match ($state) {
                    'not_renewed' => 'Не продлил',
                    'no_payment' => 'Без оплат',
                    default => '',
                })),

            ExportColumn::make('last_payment_at')
                ->label('Последний платёж: дата')
                ->state(fn (User $r): ?string => self::lastPayment($r)?->created_at?->format('d.m.Y'))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('last_payment_amount')
                ->label('Последний платёж: сумма')
                ->state(fn (User $r): ?string => self::lastPayment($r)?->amount)
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('debt_amount')
                ->label('Сумма долга, ₽')
                ->state(function (User $r, array $options): ?string {
                    $info = self::debtAmountInfo($r, $options['years'] ?? []);
                    if ($info['amount'] === null) {
                        return null;
                    }

                    return ($info['missing'] > 0 ? '≈ ' : '').number_format($info['amount'], 2, '.', '');
                })
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('debt_amount_approximate')
                ->label('Сумма приблизительная')
                ->state(fn (User $r, array $options): string => self::debtAmountInfo($r, $options['years'] ?? [])['missing'] > 0 ? 'да' : '')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('promise_date')
                ->label('Обещание: дата')
                ->state(fn (User $r): ?string => self::activePromise($r)?->promised_at?->format('d.m.Y'))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('promise_amount')
                ->label('Обещание: сумма')
                ->state(fn (User $r): ?string => self::activePromise($r)?->amount)
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('promise_note')
                ->label('Обещание: комментарий')
                ->state(fn (User $r): ?string => self::activePromise($r)?->note)
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('has_telegram')
                ->label('TG')
                ->state(fn (User $r): string => $r->telegram_id ? 'да' : '')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('has_vk')
                ->label('VK')
                ->state(fn (User $r): string => $r->vk_id ? 'да' : '')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Экспорт должников завершён, обработано '.number_format($export->successful_rows).' записей.';
        if ($failed = $export->getFailedRowsCount()) {
            $body .= ' Не удалось экспортировать '.number_format($failed).' строк.';
        }

        return $body;
    }

    /**
     * @param  array<int|string>  $years
     */
    private static function block(User $r, array $years = []): ?CourseBlock
    {
        $lookup = self::blocksLookup($years);

        return $lookup[$r->course_id.':'.$r->ref_block_number] ?? null;
    }

    /**
     * @param  array<int|string>  $years
     * @return list<int>
     */
    private static function normalizeYears(array $years): array
    {
        $norm = array_values(array_unique(array_filter(
            array_map(static fn ($y) => (int) $y, $years),
            static fn (int $y) => $y > 0,
        )));
        sort($norm);

        return $norm;
    }

    private static function lastPayment(User $r): ?Payment
    {
        if (! $r->last_payment_id) {
            return null;
        }

        return Payment::find($r->last_payment_id);
    }

    /**
     * @param  array<int|string>  $years
     * @return array<string, CourseBlock>
     */
    private static function blocksLookup(array $years = []): array
    {
        $norm = self::normalizeYears($years);
        $sig = empty($norm) ? 'all' : implode('-', $norm);

        return self::$blocksLookup[$sig] ??= app(DebtorsReport::class)->forYears($norm)->blocksLookup();
    }

    /**
     * @return array<int, string>
     */
    private static function courseTitles(): array
    {
        return self::$courseTitles ??= app(DebtorsReport::class)->courseTitles();
    }

    /**
     * @param  array<int|string>  $years
     * @return array{amount:?float, missing:int}
     */
    private static function debtAmountInfo(User $r, array $years = []): array
    {
        $norm = self::normalizeYears($years);
        $sig = empty($norm) ? 'all' : implode('-', $norm);
        $key = $r->id.':'.$r->course_id.':'.$sig;
        if (isset(self::$debtAmountCache[$key])) {
            return self::$debtAmountCache[$key];
        }

        $blocks = Debtors::debtBlocks(
            (int) $r->id,
            (int) $r->course_id,
            (int) $r->ref_block_number,
            $norm,
        );
        $info = app(DebtorsReport::class)->computeDebtAmount($r, (int) $r->course_id, $blocks);

        return self::$debtAmountCache[$key] = [
            'amount' => $info['amount'],
            'missing' => $info['missing_tariffs'],
        ];
    }

    private static function activePromise(User $r): ?PaymentPromise
    {
        $key = $r->id.':'.$r->course_id;
        if (array_key_exists($key, self::$promiseCache)) {
            return self::$promiseCache[$key];
        }

        $row = PaymentPromise::query()
            ->forPair((int) $r->id, (int) $r->course_id)
            ->where('status', PaymentPromise::STATUS_ACTIVE)
            ->orderByDesc('promised_at')
            ->first();

        return self::$promiseCache[$key] = $row;
    }
}
