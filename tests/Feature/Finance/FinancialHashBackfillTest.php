<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Enums\IpExpenseCategory;
use App\Models\IpExpense;
use App\Support\FinancialHash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * PQC-инвентарь §2/§5, lane B: backfill персистентных хэшей без потери
 * идемпотентности. Dry-run не пишет; apply идемпотентен; dual-read узнаёт
 * оба формата; невосстановимые строки не переписываются.
 */
class FinancialHashBackfillTest extends TestCase
{
    use RefreshDatabase;

    private function legacyRow(string $sourceTab, string $date, string $payee, string $amount, string $currency, string $key): IpExpense
    {
        return IpExpense::query()->create([
            'spent_at' => $date,
            'payee' => $payee,
            'amount' => $amount,
            'currency' => $currency,
            'category' => IpExpenseCategory::Contractors->value,
            'source_tab' => $sourceTab,
            'import_hash' => FinancialHash::legacy($key),
        ]);
    }

    /** @test */
    public function dry_run_is_read_only_and_apply_is_idempotent_with_dual_read(): void
    {
        $bookKey = 'Октябрь 2025|2025-11-10|Поставщик Альфа|100.00|1';
        $statementKey = 'Выписка Точка 2026-08|2026-08-05|Хостинг Timeweb|300.00|RUB|1';
        $book = $this->legacyRow('Октябрь 2025', '2025-11-10', 'Поставщик Альфа', '100.00', 'RUB', $bookKey);
        $statement = $this->legacyRow('Выписка Точка 2026-08', '2026-08-05', 'Хостинг Timeweb', '300.00', 'RUB', $statementKey);

        $this->assertTrue(FinancialHash::exists($bookKey));
        $this->assertTrue(FinancialHash::exists($statementKey));

        $this->assertSame(0, Artisan::call('finance:backfill-import-hashes'));
        $output = Artisan::output();
        $this->assertStringContainsString('dry-run', $output);
        $this->assertStringContainsString('кандидатов 2', $output);
        $this->assertStringContainsString('ledger rerecord: legacy 0', $output);

        $this->assertSame(FinancialHash::legacy($bookKey), $book->fresh()->import_hash);
        $this->assertSame(FinancialHash::legacy($statementKey), $statement->fresh()->import_hash);

        $this->assertSame(0, Artisan::call('finance:backfill-import-hashes', ['--apply' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('ЗАПИСАНО', $output);
        $this->assertStringContainsString('изменено 2', $output);

        $this->assertSame(FinancialHash::current($bookKey), $book->fresh()->import_hash);
        $this->assertSame(FinancialHash::current($statementKey), $statement->fresh()->import_hash);
        $this->assertTrue(FinancialHash::exists($bookKey));
        $this->assertTrue(FinancialHash::exists($statementKey));

        // Повтор: nothing to do, neither hash nor row count drifts.
        $this->assertSame(0, Artisan::call('finance:backfill-import-hashes', ['--apply' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('уже в нужном формате 2', $output);
        $this->assertStringContainsString('изменено 0', $output);
        $this->assertSame(2, IpExpense::query()->count());

        // Откат миграции восстанавливает legacy-хэш, dual-read не ломается.
        $this->assertSame(0, Artisan::call('finance:backfill-import-hashes', ['--rollback' => true, '--apply' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('sha256 → sha1', $output);
        $this->assertStringContainsString('изменено 2', $output);
        $this->assertSame(FinancialHash::legacy($bookKey), $book->fresh()->import_hash);
        $this->assertTrue(FinancialHash::exists($bookKey));
    }

    /** @test */
    public function flag_on_writes_versioned_hashes_and_reimport_stays_idempotent(): void
    {
        config(['features.pqc_financial_sha256' => true]);

        $this->assertSame(0, Artisan::call('ip-expenses:import-book', [
            'path' => __DIR__.'/../../fixtures/ip-book-snapshot',
            '--apply' => true,
        ]));
        $this->assertSame(8, IpExpense::query()->count());
        $this->assertSame(0, IpExpense::query()->where('import_hash', 'not like', FinancialHash::SHA256_PREFIX.'%')->count());

        $this->assertSame(0, Artisan::call('ip-expenses:import-book', [
            'path' => __DIR__.'/../../fixtures/ip-book-snapshot',
            '--apply' => true,
        ]));
        $this->assertStringContainsString('уже в базе: 8', Artisan::output());
        $this->assertSame(8, IpExpense::query()->count());

        // Выписки используют другой формат ключа (с валютой) — он тоже пишется
        // и тоже читается dual-read'ом на повторном прогоне.
        $statement = [
            'bank' => 'tochka',
            'file' => __DIR__.'/../../fixtures/bank-statements/tochka/2026-08-debits.csv',
            '--month' => '2026-08',
            '--apply' => true,
        ];
        $this->assertSame(0, Artisan::call('ip-expenses:import-statement', $statement));
        $this->assertSame(14, IpExpense::query()->count());
        $this->assertSame(6, IpExpense::query()->where('source_tab', 'Выписка Точка 2026-08')->count());
        $this->assertSame(0, IpExpense::query()->where('import_hash', 'not like', FinancialHash::SHA256_PREFIX.'%')->count());

        $this->assertSame(0, Artisan::call('ip-expenses:import-statement', $statement));
        $this->assertStringContainsString('уже в базе: 6', Artisan::output());
        $this->assertSame(14, IpExpense::query()->count());
    }

    /** @test */
    public function backfill_reconstructs_real_import_keys_and_dry_run_sees_no_new_rows(): void
    {
        // Реальные импортёры (flag OFF) пишут legacy-хэши, включая легитимные
        // дубликаты (occurrence) — backfill обязан восстановить каждый ключ.
        $this->assertSame(0, Artisan::call('ip-expenses:import-book', [
            'path' => __DIR__.'/../../fixtures/ip-book-snapshot',
            '--apply' => true,
        ]));
        $this->assertSame(0, Artisan::call('ip-expenses:import-statement', [
            'bank' => 'tochka',
            'file' => __DIR__.'/../../fixtures/bank-statements/tochka/2026-08-debits.csv',
            '--month' => '2026-08',
            '--apply' => true,
        ]));
        $this->assertSame(14, IpExpense::query()->count());

        $stats = FinancialHash::backfillImportHashes(true);
        $this->assertSame(14, $stats['changed']);
        $this->assertSame(0, $stats['skipped']);
        $this->assertSame(0, IpExpense::query()->where('import_hash', 'not like', FinancialHash::SHA256_PREFIX.'%')->count());

        $this->assertSame(0, Artisan::call('ip-expenses:import-book', [
            'path' => __DIR__.'/../../fixtures/ip-book-snapshot',
        ]));
        $this->assertStringContainsString('уже в базе: 8', Artisan::output());

        $this->assertSame(0, Artisan::call('ip-expenses:import-statement', [
            'bank' => 'tochka',
            'file' => __DIR__.'/../../fixtures/bank-statements/tochka/2026-08-debits.csv',
            '--month' => '2026-08',
        ]));
        $this->assertStringContainsString('уже в базе: 6', Artisan::output());
        $this->assertSame(14, IpExpense::query()->count());
    }

    /** @test */
    public function unreconstructable_rows_are_skipped_not_rewritten(): void
    {
        $row = IpExpense::query()->create([
            'payee' => 'Ручная правка',
            'amount' => '1.00',
            'currency' => 'RUB',
            'category' => IpExpenseCategory::Contractors->value,
            'source_tab' => 'Ручная запись',
            'import_hash' => 'manual-legacy-value',
        ]);

        $this->assertSame(0, Artisan::call('finance:backfill-import-hashes', ['--apply' => true]));
        $this->assertStringContainsString('пропущено 1', Artisan::output());
        $this->assertSame('manual-legacy-value', $row->fresh()->import_hash);
    }
}
