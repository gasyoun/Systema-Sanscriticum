<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ClubDmWave;
use Illuminate\Console\Command;
use Throwable;

/**
 * Письма о клубе по подписке из личного аккаунта @rusamskrtam.
 *
 * Сухой прогон — поведение по умолчанию. `--apply` требует включенного
 * CLUB_DM_WAVE_ENABLED и утвержденной когорты, которую пишет `--prepare`:
 * код не должен уметь отправить сотню сообщений от одного забытого флага.
 *
 * Почему когорта — файл: человек видит, кому именно уйдет письмо, до отправки.
 * Живая перепроверка согласия, личного чата и действующей подписки остается на
 * `--apply`; она защищает от того, что человек отписался или уже купил клуб
 * между подготовкой и прогоном.
 */
final class ClubDmWaveCommand extends Command
{
    protected $signature = 'club:dm-wave
        {--apply : поставить сообщения в очередь (без флага — только показать)}
        {--prepare : собрать когорту из оплат за --months и записать CSV}
        {--months= : окно оплат в месяцах (по умолчанию из конфига)}
        {--limit=0 : сколько постановок за прогон (0 — из конфига)}
        {--cohort= : путь к утвержденной CSV (uid,chat_id)}
        {--show-text : в сухом прогоне показать текст первого готового адресата}
        {--status : состояние поставленных сообщений}';

    protected $description = 'Письма о клубе по подписке из личного аккаунта @rusamskrtam: только оплатившие курсы за 6 месяцев, только согласные и только писавшие в аккаунт.';

    public function handle(ClubDmWave $wave): int
    {
        $cohortOption = $this->cohortOption();
        $months = $this->monthsOption();

        if ($this->option('status')) {
            try {
                $status = $wave->status($cohortOption);
            } catch (Throwable $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->table(
                ['показатель', 'значение'],
                array_map(
                    static fn (string $key, int $value): array => [$key, $value],
                    array_keys($status),
                    array_values($status),
                ),
            );

            return self::SUCCESS;
        }

        if ($this->option('prepare')) {
            try {
                $result = $wave->prepare($months, $cohortOption);
            } catch (Throwable $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->reportSnapshot($result['snapshot']);
            $this->info('Когорта записана: '.$result['cohort_path']);
            $this->info('Невошедшие с причинами: '.$result['excluded_path']);
            $this->line('Проверьте оба файла. Затем поставьте когорту в очередь: club:dm-wave --apply');
            $this->line('Ничего не отправлено и не поставлено в очередь.');

            return self::SUCCESS;
        }

        if (! $this->option('apply')) {
            try {
                $snapshot = $wave->snapshot($months);
            } catch (Throwable $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->reportSnapshot($snapshot);

            if ((bool) $this->option('show-text')) {
                $first = $snapshot['ready'][0] ?? null;
                if ($first === null) {
                    $this->warn('Готовых адресатов нет — показывать нечего.');
                } else {
                    $user = User::query()->find($first['uid']);
                    if ($user !== null) {
                        $this->newLine();
                        $this->line('— пример текста для uid '.$first['uid'].' —');
                        $this->line($wave->render($user));
                    }
                }
            }

            $this->line('Это был сухой прогон. Ничего не отправлено и не поставлено в очередь.');

            return self::SUCCESS;
        }

        if (! (bool) config('club_dm.enabled')) {
            $this->error('CLUB_DM_WAVE_ENABLED выключен — волна не запускается. Флаг включается осознанно.');

            return self::FAILURE;
        }

        if ($cohortOption !== null && ! is_file($cohortOption)) {
            $this->error('Файл когорты не найден: '.$cohortOption);

            return self::FAILURE;
        }

        $limit = (int) $this->option('limit');
        if ($limit <= 0) {
            $limit = max(1, (int) config('club_dm.per_run', 10));
        }

        try {
            $stats = $wave->run(true, $limit, $cohortOption);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($stats['empty']) {
            $this->info('Когорта пуста или не найдена: '
                .(string) ($cohortOption ?? config('club_dm.cohort_path')));

            return self::SUCCESS;
        }

        if ($stats['rows'] !== []) {
            $this->table(
                ['uid', 'статус'],
                array_map(
                    static fn (array $row): array => [$row['uid'], $row['status']],
                    $stats['rows'],
                ),
            );
        }

        $this->info(sprintf(
            'Очередь: поставлено %d, пропущено %d',
            $stats['queued'],
            $stats['skipped'],
        ));
        if ($stats['queued'] > 0) {
            $this->line('Доставка — ближайшим заходом telegram-support:sync (не более 20 за проход).');
        }
        $this->line('Ничего не отправлено из этого процесса: письма ставит в очередь support-контур.');

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $snapshot */
    private function reportSnapshot(array $snapshot): void
    {
        $this->line(sprintf(
            'Окно оплат: с %s по %s (%d мес.)',
            (string) $snapshot['since'],
            now()->toDateTimeString(),
            (int) $snapshot['months'],
        ));
        $this->line('Аккаунт отправителя: '.$snapshot['account_name']
            .($snapshot['account_id'] !== null
                ? ' (id '.$snapshot['account_id'].', включен)'
                : ' (НЕ найден или выключен)'));

        $labels = [
            'payers' => 'Плательщиков курсов',
            'ready' => 'Готовы к отправке',
            'no_chat' => 'Нет диалога в аккаунте',
            'no_private_chat' => 'Только группа / не личка',
            'no_inbound' => 'Личка без входящих',
            'no_consent' => 'Нет согласия на рассылку',
            'active_member' => 'Уже платная подписка',
            'internal' => 'Служебный аккаунт',
        ];

        $rows = [];
        foreach ($labels as $key => $label) {
            if (array_key_exists($key, $snapshot['counts'])) {
                $rows[] = [$label, $snapshot['counts'][$key]];
            }
        }
        $this->table(['показатель', 'человек'], $rows);
    }

    private function monthsOption(): ?int
    {
        $raw = $this->option('months');

        return is_numeric($raw) && (int) $raw > 0 ? (int) $raw : null;
    }

    private function cohortOption(): ?string
    {
        $raw = $this->option('cohort');

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
    }
}
