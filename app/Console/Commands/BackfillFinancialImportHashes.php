<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\FinancialHash;
use Illuminate\Console\Command;

/**
 * PQC lane B: backfill `ip_expenses.import_hash` в `sha256:<hex>` (dual-read
 * оставляет старые хэши рабочими), плюс read-only перепись ключей сторно.
 *
 * По умолчанию dry-run: ничего не пишется. `--apply` выполняет тот же план,
 * что и миграция 2026_12_07_010000. `--rollback` возвращает legacy-хэши
 * (тоже с сухим прогоном). На проде запуск --apply — человеческий шаг после
 * проверки dry-run; сам PR флаг записи новых хэшей держит ВЫКЛ.
 */
class BackfillFinancialImportHashes extends Command
{
    protected $signature = 'finance:backfill-import-hashes
        {--apply : Записать обратно совместимые хэши; без флага — только отчет}
        {--rollback : Направление: versioned хэш → legacy sha1}';

    protected $description = 'Backfill финансовых SHA-1-хэшей в SHA-256 (dry-run по умолчанию, dual-read, идемпотентно)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $rollback = (bool) $this->option('rollback');
        $mode = $apply ? 'ЗАПИСАНО' : 'dry-run';

        $stats = $rollback
            ? FinancialHash::rollbackImportHashes($apply)
            : FinancialHash::backfillImportHashes($apply);
        $direction = $rollback ? 'sha256 → sha1' : 'sha1 → sha256';

        $this->info("[{$mode}] import_hash ({$direction}): строк {$stats['total']}, кандидатов {$stats['candidates']}, "
            ."уже в нужном формате {$stats['already']}, изменено {$stats['changed']}, пропущено {$stats['skipped']}.");

        $keys = FinancialHash::rerecordKeyCensus();
        $this->info("[read-only] ledger rerecord: legacy {$keys['legacy']}, sha256 {$keys['current']}, прочие {$keys['other']}.");

        if (! $apply) {
            $this->info('Dry-run: ничего не записано. Для записи запустите с --apply.');
        }

        return self::SUCCESS;
    }
}
