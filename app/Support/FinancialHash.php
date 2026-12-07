<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\IpExpense;
use App\Models\MoneyMovement;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Персистентные финансовые хэши: dual-read legacy/current (PQC §2/§5, lane B).
 *
 * Старые строки хранят sha1-идентификатор; новые получают `sha256:<hex>`
 * (префикс distinguishing алгоритм без изменения длины/уникальности колонки).
 * Чтение всегда проверяет ОБА вида — иначе мигрированная строка выглядела бы
 * как новая и импорт/сторно дублировались бы. Запись нового вида включается
 * флагом features.pqc_financial_sha256 (по умолчанию ВЫКЛ: PR прод-инертен).
 *
 * Единственный вызов legacy-хэша в app/ явно разрешён в allow-list гейта
 * с причиной: пока в базе есть legacy-строки, dual-read обязан их узнавать.
 */
final class FinancialHash
{
    public const SHA256_PREFIX = 'sha256:';

    public static function legacy(string $key): string
    {
        return hash('sha1', $key);
    }

    public static function current(string $key): string
    {
        return self::SHA256_PREFIX.hash('sha256', $key);
    }

    /** @return array{0: string, 1: string} */
    public static function candidates(string $key): array
    {
        return [self::legacy($key), self::current($key)];
    }

    public static function exists(string $key): bool
    {
        return IpExpense::query()->whereIn('import_hash', self::candidates($key))->exists();
    }

    public static function forWrite(string $key): string
    {
        return (bool) config('features.pqc_financial_sha256')
            ? self::current($key)
            : self::legacy($key);
    }

    public static function rerecordLegacy(MoneyMovement $reversed): string
    {
        return 'rerecord:'.$reversed->id.':'.self::legacy((string) $reversed->evidence_key);
    }

    public static function rerecordCurrent(MoneyMovement $reversed): string
    {
        return 'rerecord:'.$reversed->id.':'.self::current((string) $reversed->evidence_key);
    }

    /** @return array<int, string> */
    public static function rerecordCandidates(MoneyMovement $reversed): array
    {
        return array_values(array_unique([self::rerecordLegacy($reversed), self::rerecordCurrent($reversed)]));
    }

    public static function rerecordForWrite(MoneyMovement $reversed): string
    {
        return (bool) config('features.pqc_financial_sha256')
            ? self::rerecordCurrent($reversed)
            : self::rerecordLegacy($reversed);
    }

    /**
     * Read-only перепись ключей сторно: сколько строк ещё в legacy-формате.
     * Данные money_movements неизменяемы (триггер 2026_09_24_150000), поэтому
     * «миграция» ключей — это dual-read + новые записи в current-формате,
     * а не UPDATE существующих строк.
     *
     * @return array{legacy: int, current: int, other: int}
     */
    public static function rerecordKeyCensus(): array
    {
        $stats = ['legacy' => 0, 'current' => 0, 'other' => 0];

        DB::table('money_movements')
            ->whereNotNull('evidence_key')
            ->where('evidence_key', 'like', 'rerecord:%')
            ->select('id', 'evidence_key')
            ->orderBy('id')
            ->chunkById(500, function ($rows) use (&$stats): void {
                foreach ($rows as $row) {
                    $key = (string) $row->evidence_key;
                    if (preg_match('/^rerecord:\d+:sha256:[0-9a-f]{64}$/', $key) === 1) {
                        $stats['current']++;
                    } elseif (preg_match('/^rerecord:\d+:[0-9a-f]{40}$/', $key) === 1) {
                        $stats['legacy']++;
                    } else {
                        $stats['other']++;
                    }
                }
            });

        return $stats;
    }

    /**
     * Backfill `ip_expenses.import_hash`: только строки, чей legacy-хэш
     * восстанавливается из самих полей и совпадает с записанным. Всё, что
     * восстановить нельзя (старые тестовые/ручные значения), пропускается —
     * деньги не переписываются по догадке.
     *
     * @return array{total: int, candidates: int, changed: int, skipped: int, already: int}
     */
    public static function backfillImportHashes(bool $apply): array
    {
        return self::walkImportHashes($apply, false);
    }

    /**
     * Обратный проход: versioned хэш → legacy. Нужен для отката миграции
     * без потери dual-read совместимости со старым кодом.
     *
     * @return array{total: int, candidates: int, changed: int, skipped: int, already: int}
     */
    public static function rollbackImportHashes(bool $apply): array
    {
        return self::walkImportHashes($apply, true);
    }

    /** @return array{total: int, candidates: int, changed: int, skipped: int, already: int} */
    private static function walkImportHashes(bool $apply, bool $rollback): array
    {
        $stats = ['total' => 0, 'candidates' => 0, 'changed' => 0, 'skipped' => 0, 'already' => 0];
        $seen = [];

        DB::table('ip_expenses')
            ->select('id', 'spent_at', 'payee', 'amount', 'currency', 'source_tab', 'import_hash')
            ->orderBy('id')
            ->chunkById(500, function ($rows) use (&$stats, &$seen, $apply, $rollback): void {
                foreach ($rows as $row) {
                    $stats['total']++;
                    $stored = (string) $row->import_hash;
                    // already: нужный формат уже записан. При прямом проходе
                    // это versioned хэш, при откате — наоборот, legacy.
                    $alreadyInTargetFormat = $rollback
                        ? ! str_starts_with($stored, self::SHA256_PREFIX)
                        : str_starts_with($stored, self::SHA256_PREFIX);
                    if ($alreadyInTargetFormat) {
                        $stats['already']++;

                        continue;
                    }

                    $sourceTab = (string) $row->source_tab;
                    $date = $row->spent_at === null ? '' : substr((string) $row->spent_at, 0, 10);
                    $amount = bcadd((string) $row->amount, '0', 2);
                    $base = $sourceTab.'|'.$date.'|'.$row->payee.'|'.$amount;

                    // Выписки H4200 добавляют валюту в ключ; книга H4188 — нет.
                    if (str_starts_with($sourceTab, 'Выписка ')) {
                        $base .= '|'.(string) $row->currency;
                    }

                    $seen[$base] = ($seen[$base] ?? 0) + 1;
                    $key = $base.'|'.$seen[$base];
                    $legacy = self::legacy($key);
                    $current = self::current($key);

                    // Кандидатом считаем только строку, чей записанный хэш
                    // доказательно восстанавливается из полей.
                    $storedIsExpected = $rollback ? $stored === $current : $stored === $legacy;
                    if (! $storedIsExpected) {
                        $stats['skipped']++;

                        continue;
                    }

                    $stats['candidates']++;
                    if (! $apply) {
                        $stats['changed']++;

                        continue;
                    }

                    try {
                        DB::table('ip_expenses')
                            ->where('id', $row->id)
                            ->update(['import_hash' => $rollback ? $legacy : $current]);
                        $stats['changed']++;
                    } catch (QueryException) {
                        // Уникальный индекс не дал перезаписать хэш другой строки —
                        // оставляем как есть и честно считаем пропуском.
                        $stats['skipped']++;
                    }
                }
            });

        return $stats;
    }
}
