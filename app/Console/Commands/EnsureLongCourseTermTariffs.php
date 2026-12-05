<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Membership\LongCourseTermCatalog;
use Illuminate\Console\Command;

/**
 * H8796 — идемпотентно создаёт/активирует квартальные (−5%) и годовые (−15%)
 * тарифы на длинных курсах и пересчитывает EUR-цены для пейлистов с `ceil`.
 * По умолчанию dry-run; запись в БД только при `--apply`.
 */
class EnsureLongCourseTermTariffs extends Command
{
    protected $signature = 'courses:ensure-long-term-tariffs
        {--apply : Create/update quarterly and annual tariffs and write EUR paylist prices}
        {--fx-rate= : Explicit RUB per 1 EUR rate when live FX provider is unavailable}';

    protected $description = 'Ensure 3m (-5%) and 12m (-15%) term tariffs and ceil EUR paylist prices on long courses (H8796)';

    public function handle(LongCourseTermCatalog $catalog): int
    {
        $apply = (bool) $this->option('apply');
        $rawFx = $this->option('fx-rate');
        $fxRate = $rawFx !== null && $rawFx !== '' ? (float) $rawFx : null;

        if ($fxRate !== null && $fxRate <= 0) {
            $this->error('--fx-rate must be positive.');

            return self::FAILURE;
        }

        $reports = $catalog->ensureAll($apply, $fxRate);

        if ($reports === []) {
            $this->warn('No matching active long courses with whole-block tariffs found.');

            return self::SUCCESS;
        }

        foreach ($reports as $report) {
            $this->info(sprintf(
                '#%d %s (%s) · anchor=block_%d · block_price=%s ₽ · fx_eur=%s',
                $report['course_id'],
                $report['slug'],
                $report['title'],
                $report['anchor_block'],
                number_format((float) $report['block_price'], 0, '.', ' '),
                $report['fx_rate'] !== null ? number_format((float) $report['fx_rate'], 4, '.', ' ') : 'n/a',
            ));

            foreach ($report['tariffs'] as $t) {
                $this->line(sprintf(
                    '  [%s] %dm (blocks %d–%d): full=%s ₽ · discounted=%s ₽ (id=%s)',
                    $t['action'],
                    $t['months'],
                    $t['start_block'],
                    $t['end_block'],
                    number_format((float) $t['rub_price'], 0, '.', ' '),
                    number_format((float) $t['discounted_rub'], 0, '.', ' '),
                    $t['tariff_id'] ?? 'new',
                ));
            }

            foreach ($report['eur_rows'] as $eur) {
                $this->line(sprintf(
                    '    paylist EUR [%s] tariff#%s (%s): %s ₽ -> %s €',
                    $eur['action'],
                    $eur['tariff_id'],
                    $eur['title'],
                    number_format((float) $eur['rub_price'], 0, '.', ' '),
                    $eur['eur_price'] !== null ? number_format((float) $eur['eur_price'], 0, '.', ' ') : '—',
                ));
            }
        }

        if (! $apply) {
            $this->comment('Dry-run complete — no database writes performed. Pass --apply to persist.');
        }

        return self::SUCCESS;
    }
}
