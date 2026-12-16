<?php

declare(strict_types=1);

use App\Support\FinancialHash;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * PQC-инвентарь §2/§5, lane B: перекодировать импортные хэши в
     * versioned `sha256:<hex>` по месту. Исходные поля остаются на месте,
     * каждый хэш перед заменой проверяется восстановлением legacy-значения —
     * невосстановимые строки не трогаются.
     *
     * Уникальный индекс import_hash сохраняется; dual-read в импортёрах
     * recognize и старый, и новый формат до полного вывода legacy из обихода.
     *
     * Ledger-ключи `rerecord:` НЕ переписываются: money_movements защищён
     * триггером неизменяемости (2026_09_24_150000). Их миграция — dual-read
     * + запись новых ключей в current-формате (см. FinancialHash::rerecordCandidates).
     */
    public function up(): void
    {
        if (! Schema::hasTable('ip_expenses')) {
            return;
        }

        FinancialHash::backfillImportHashes(true);
    }

    public function down(): void
    {
        if (! Schema::hasTable('ip_expenses')) {
            return;
        }

        FinancialHash::rollbackImportHashes(true);
    }
};
