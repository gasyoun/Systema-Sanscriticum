<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DebtDmWave;
use Illuminate\Console\Command;

/**
 * Волна напоминаний должникам из личного аккаунта.
 *
 * Запускается планировщиком ежеминутно? Нет — ежечасно, с потолком per_run,
 * поэтому темп = 10 сообщений в час. Это не «мягкость», а расчёт: аккаунт один
 * и он же держит поддержку, MadelineProto при флуде уходит в сон на часы и
 * везёт с собой живые ответы студентам.
 *
 * Сухой прогон — поведение по умолчанию. `--apply` требует ВКЛЮЧЁННОГО
 * DEBTS_DM_WAVE_ENABLED: код не должен уметь отправить сорок сообщений от
 * одного забытого ключа в командной строке.
 */
class DebtDmWaveCommand extends Command
{
    protected $signature = 'debts:dm-wave
        {--apply : поставить сообщения в очередь (без флага — только показать)}
        {--limit=0 : сколько пар за прогон (0 — из конфига)}
        {--cohort= : путь к утверждённому CSV (uid,cid,mode)}
        {--show-text : в сухом прогоне напечатать текст каждого сообщения}
        {--status : только состояние прогона}';

    protected $description = 'Волна напоминаний должникам из личного аккаунта: кабинет-ссылка, только утверждённая когорта, 10/час.';

    public function handle(DebtDmWave $wave): int
    {
        if ($this->option('status')) {
            $state = $wave->state();
            $queued = array_filter($state, static fn ($row): bool => ($row['status'] ?? '') === 'queued');
            $paid = array_filter($state, static fn ($row): bool => ($row['status'] ?? '') === 'no_debt');

            $this->table(['поставлено', 'долга нет на момент прогона', 'всего строк журнала'], [[
                count($queued), count($paid), count($state),
            ]]);

            return self::SUCCESS;
        }

        $apply = (bool) $this->option('apply');

        if ($apply && ! (bool) config('debts_dm.enabled')) {
            $this->error('DEBTS_DM_WAVE_ENABLED выключен — волна не запускается. Флаг включается осознанно.');

            return self::FAILURE;
        }

        $limit = (int) $this->option('limit');
        if ($limit <= 0) {
            $limit = max(1, (int) config('debts_dm.per_run'));
        }

        $cohort = $this->option('cohort');
        if (is_string($cohort) && $cohort !== '' && ! is_file($cohort)) {
            $this->error('Файл когорты не найден: '.$cohort);

            return self::FAILURE;
        }

        $stats = $wave->run($apply, $limit, is_string($cohort) && $cohort !== '' ? $cohort : null);

        if ($stats['rows'] === []) {
            $this->info('Нечего делать: когорта пуста или все строки уже в журнале.');
        } else {
            $this->table(
                ['uid', 'статус', 'блоки', 'сумма'],
                array_map(static fn (array $row): array => [
                    $row['uid'],
                    $row['status'],
                    $row['blocks'] ?? '—',
                    $row['amount'] ?? '—',
                ], $stats['rows']),
            );
        }

        $this->info(sprintf(
            '%s: поставлено в очередь %d, пропущено %d',
            $apply ? 'очередь' : 'сухой прогон',
            $stats['queued'],
            $stats['skipped'],
        ));

        if (! $apply) {
            if ((bool) $this->option('show-text')) {
                foreach ($stats['rows'] as $row) {
                    if (($row['status'] ?? '') !== 'would_send') {
                        continue;
                    }
                    $this->newLine();
                    $this->line('— uid '.$row['uid'].' —');
                    $this->line((string) ($row['text'] ?? ''));
                }
            }

            $this->line('Это был сухой прогон. Ничего не отправлено и не поставлено в очередь.');
        }

        return self::SUCCESS;
    }
}
