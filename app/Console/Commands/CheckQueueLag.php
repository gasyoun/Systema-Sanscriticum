<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Roles;
use Filament\Notifications\Notification;
use Illuminate\Console\Command;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Очередь-сторож (H4194, SLI-3 census S2): pending-jobs count + возраст самого
 * старого задания на очередь.
 *
 * Motive: `cabinet:probe` ходит по HTTP-поверхностям — застрявший `queue:work`
 * (N2-класс: письма/уведомления не отправляются, а страницы отдают 200) не
 * трогает ни одну из них. Прямое чтение таблицы `jobs`, а не
 * `queue:monitor` — последний требует настроенных size-порогов на очередь в
 * config/queue.php, которых в этом проекте нет, и добавлять их ради одной
 * пробы было бы третьим фреймворком поверх уже двух (docs idiom).
 *
 * Отдельная строка cron через systema-watchdog-run.sh — тот же мотив, что у
 * guards:resources: сторож не должен зависеть от того же планировщика,
 * зависание которого он обязан заметить.
 */
class CheckQueueLag extends Command
{
    protected $signature = 'guards:queue-lag {--dry : Только показать вердикт, без уведомлений}';

    protected $description = 'Возраст самого старого задания в очереди — критично при выходе за порог config/guard_pack.php';

    public function handle(QueueManager $queues): int
    {
        $now = time();
        $records = array_merge($this->databaseRows(), $this->redisRows($queues, $now));

        if ($records === []) {
            $this->info('Очереди пусты.');

            return self::SUCCESS;
        }

        $maxAgeMinutes = (int) config('guard_pack.queue_oldest_job_max_minutes', 30);
        $table = [];
        $alerts = [];
        foreach ($records as $row) {
            $ageMinutes = intdiv(max(0, $now - $row['oldest_available_at']), 60);
            $table[] = [$row['queue'], $row['pending'], $ageMinutes.' мин'];

            if ($ageMinutes > $maxAgeMinutes) {
                $alerts[] = sprintf(
                    '%s: %d ожидающих, старейшее %d мин (порог %d)',
                    $row['queue'],
                    $row['pending'],
                    $ageMinutes,
                    $maxAgeMinutes,
                );
            }
        }

        $this->table(['Очередь', 'Ожидает', 'Возраст старейшего'], $table);

        if ($alerts === []) {
            $this->info('Очереди в норме.');

            return self::SUCCESS;
        }

        $this->warn('Пороги превышены:');
        foreach ($alerts as $alert) {
            $this->line('  • '.$alert);
        }

        if ($this->option('dry')) {
            $this->comment('--dry: уведомления не отправлены.');

            return self::SUCCESS;
        }

        $this->notifyAdmins('Очередь встала', implode(' ', $alerts));

        return self::SUCCESS;
    }

    /**
     * @return list<array{queue: string, pending: int, oldest_available_at: int}>
     */
    private function databaseRows(): array
    {
        if (! DB::getSchemaBuilder()->hasTable('jobs')) {
            $this->comment('Таблица jobs не существует — очередь на database-драйвере не используется, проверка пропущена.');

            return [];
        }

        return DB::table('jobs')
            ->selectRaw('queue, count(*) as pending, min(available_at) as oldest_available_at')
            ->groupBy('queue')
            ->get()
            ->map(fn (object $row): array => [
                'queue' => (string) $row->queue,
                'pending' => (int) $row->pending,
                'oldest_available_at' => (int) $row->oldest_available_at,
            ])
            ->all();
    }

    /**
     * Читает очереди, которые обслуживает Horizon в текущем окружении. В
     * production это redis/redis-long/redis-lectures; таблица jobs у них пуста,
     * поэтому без этого чтения сторож считал Redis-очереди здоровыми.
     *
     * @return list<array{queue: string, pending: int, oldest_available_at: int}>
     */
    private function redisRows(QueueManager $queues, int $now): array
    {
        $environment = (string) app()->environment();
        $supervisors = (array) config('horizon.environments.'.$environment, []);
        if ($supervisors === []) {
            return [];
        }

        $byConnection = [];
        foreach ($supervisors as $supervisor) {
            if (! is_array($supervisor)) {
                continue;
            }
            $connection = (string) ($supervisor['connection'] ?? '');
            if ($connection === '' || config("queue.connections.{$connection}.driver") !== 'redis') {
                continue;
            }
            $names = array_map('strval', (array) ($supervisor['queue'] ?? []));
            $default = config("queue.connections.{$connection}.queue");
            if (is_string($default) && $default !== '') {
                $names[] = $default;
            }
            foreach ($names as $name) {
                if ($name !== '') {
                    $byConnection[$connection][$name] = true;
                }
            }
        }

        $rows = [];
        foreach ($byConnection as $connectionName => $names) {
            try {
                $queue = $queues->connection($connectionName);
            } catch (Throwable $e) {
                $this->warn("Redis-соединение {$connectionName} недоступно — проверка пропущена: {$e->getMessage()}");

                continue;
            }

            if (! $queue instanceof RedisQueue) {
                continue;
            }

            foreach (array_keys($names) as $name) {
                try {
                    $pending = (int) $queue->pendingSize($name);
                    $delayed = (int) $queue->delayedSize($name);
                    $reserved = (int) $queue->reservedSize($name);
                    $total = $pending + $delayed + $reserved;
                    if ($total === 0) {
                        continue;
                    }

                    // Delayed-задания ещё не готовы к обработке — их createdAt
                    // заведомо старше срока; возраст считаем по готовым и
                    // выполняемым, чтобы не поднимать ложную тревогу.
                    $jobs = $pending > 0 ? $queue->pendingJobs($name) : collect();
                    if ($reserved > 0) {
                        $jobs = $jobs->concat($queue->reservedJobs($name));
                    }
                    $oldest = $jobs
                        ->map(fn ($job) => $job->createdAt?->getTimestamp())
                        ->filter(fn ($timestamp): bool => $timestamp !== null)
                        ->min();

                    $rows[] = [
                        'queue' => $connectionName.':'.$name,
                        'pending' => $total,
                        'oldest_available_at' => $oldest ?? $now,
                    ];
                } catch (Throwable $e) {
                    $this->warn("Redis-очередь {$connectionName}:{$name} недоступна — проверка пропущена: {$e->getMessage()}");
                }
            }
        }

        return $rows;
    }

    private function notifyAdmins(string $title, string $body): void
    {
        $recipients = User::query()
            ->whereIn('role', [Roles::SUPER_ADMIN, Roles::ADMIN])
            ->get();

        if ($recipients->isEmpty()) {
            $this->error('Нет получателей с ролью админа — уведомление не отправлено.');

            return;
        }

        foreach ($recipients as $recipient) {
            Notification::make()
                ->title($title)
                ->danger()
                ->body($body)
                ->sendToDatabase($recipient);
        }

        $this->info('Уведомление отправлено получателям: '.$recipients->count());
    }
}
