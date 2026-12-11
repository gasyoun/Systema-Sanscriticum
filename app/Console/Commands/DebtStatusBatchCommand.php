<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Course;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Пакетная смена статуса обучения по утверждённому CSV.
 *
 * Зачем команда, а если бы хватило tinker. Списание долга — единственное
 * действие в этом контуре, которое нельзя откатить «переотправкой»: строка
 * `course_user` меняет и выборку должников, и то, что человек видит в кабинете.
 * Рука на такой операции должна иметь сухой прогон, отказ на битой строке и
 * журнал — три вещи, которых у ad-hoc запроса нет.
 *
 * Правила:
 *  - файл применяется целиком или не применяется вовсе: одна битая строка
 *    отменяет весь прогон (fail-closed), чтобы не получить полуприменённый
 *    список, который никто не проверял;
 *  - по умолчанию — сухой прогон, `--apply` обязателен для записи;
 *  - пара без строки `course_user` не создаётся: это пропуск с причиной, а не
 *    повод дописать человека в курс;
 *  - «уже так» — пропуск, а не повторная запись: команду можно гонять дважды.
 */
class DebtStatusBatchCommand extends Command
{
    /**
     * Первые два статуса — то, ради чего команда существует: «Покинул» снимает
     * долг с пары, «Приостановка» сохраняет его и останавливает начисление.
     *
     * Последние два — путь ОТКАТА: без них отменить ошибочное списание было бы
     * нечем (команда refused бы «Записался»), и единственным способом остался бы
     * ручной SQL. Они не разрушают ничего: возвращают человека в выборку
     * должников, то есть долг снова виден, а не прощён.
     */
    public const ALLOWED = ['Покинул', 'Приостановка', 'Записался', 'Вернулся'];

    protected $signature = 'debts:status-batch
        {--file= : CSV с колонками uid,cid,status,left_after_block}
        {--apply : записать изменения (без флага — только показать)}
        {--journal= : каталог журнала (по умолчанию storage/app/debts-status-batch)}';

    protected $description = 'Пакетная смена статуса обучения (Покинул/Приостановка) и блока выхода по утверждённому CSV: сухой прогон по умолчанию, журнал при записи.';

    public function handle(): int
    {
        $path = (string) $this->option('file');
        if ($path === '' || ! is_file($path)) {
            $this->error('Укажите существующий CSV: --file=/root/status_batch_quit.csv');

            return self::FAILURE;
        }

        [$rows, $errors] = $this->read($path);

        if ($errors !== []) {
            $this->error('Файл не применён целиком: сначала исправьте ошибки.');
            foreach ($errors as $error) {
                $this->line('  • '.$error);
            }

            return self::FAILURE;
        }

        if ($rows === []) {
            $this->info('В файле нет строк.');

            return self::SUCCESS;
        }

        $changes = [];
        $skips = [];

        foreach ($rows as $row) {
            $pivot = DB::table('course_user')
                ->where('user_id', $row['uid'])
                ->where('course_id', $row['cid'])
                ->first(['status', 'left_after_block']);

            if ($pivot === null) {
                $skips[] = ['uid' => $row['uid'], 'cid' => $row['cid'], 'why' => 'нет строки course_user'];

                continue;
            }

            $fromStatus = (string) ($pivot->status ?? '');
            $fromLeft = $pivot->left_after_block !== null ? (int) $pivot->left_after_block : null;

            if ($fromStatus === $row['status'] && $fromLeft === $row['left']) {
                $skips[] = ['uid' => $row['uid'], 'cid' => $row['cid'], 'why' => 'уже так'];

                continue;
            }

            $changes[] = [
                'uid' => $row['uid'],
                'cid' => $row['cid'],
                'name' => (string) (User::find($row['uid'])?->name ?? ('#'.$row['uid'])),
                'from_status' => $fromStatus,
                'to_status' => $row['status'],
                'from_left' => $fromLeft,
                'to_left' => $row['left'],
            ];
        }

        if ($changes !== []) {
            $this->table(
                ['uid', 'студент', 'курс', 'статус', 'блок выхода'],
                array_map(static fn (array $c): array => [
                    $c['uid'],
                    $c['name'],
                    $c['cid'],
                    ($c['from_status'] !== '' ? $c['from_status'] : '—').' → '.$c['to_status'],
                    ($c['from_left'] ?? '—').' → '.($c['to_left'] ?? '—'),
                ], $changes),
            );
        }

        foreach ($skips as $skip) {
            $this->line("пропуск: uid={$skip['uid']} cid={$skip['cid']} — {$skip['why']}");
        }

        if (! $this->option('apply')) {
            $this->info(sprintf(
                'Сухой прогон: изменилось бы %d, пропущено %d. Ничего не записано.',
                count($changes),
                count($skips),
            ));

            return self::SUCCESS;
        }

        foreach ($changes as $change) {
            DB::table('course_user')
                ->where('user_id', $change['uid'])
                ->where('course_id', $change['cid'])
                ->update([
                    'status' => $change['to_status'],
                    'left_after_block' => $change['to_left'],
                ]);
        }

        $journal = $this->writeJournal($changes, $skips);

        $this->info(sprintf('Записано %d, пропущено %d. Журнал: %s', count($changes), count($skips), $journal));

        return self::SUCCESS;
    }

    /**
     * @return array{0: list<array{uid:int, cid:int, status:string, left:int|null}>, 1: list<string>}
     */
    private function read(string $path): array
    {
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            return [[], ['не удалось открыть файл']];
        }

        $header = fgetcsv($fh, 0, ',');
        if ($header === false) {
            fclose($fh);

            return [[], ['пустой файл']];
        }

        $cols = array_map(static fn ($h): string => mb_strtolower(trim((string) $h)), $header);
        $idx = [];
        foreach (['uid', 'cid', 'status', 'left_after_block'] as $need) {
            $found = array_search($need, $cols, true);
            if ($found === false) {
                fclose($fh);

                return [[], ['в заголовке нет колонки '.$need]];
            }
            $idx[$need] = $found;
        }

        $rows = [];
        $errors = [];
        $lineNo = 1;

        while (($line = fgetcsv($fh, 0, ',')) !== false) {
            $lineNo++;
            if ($line === [null] || trim(implode('', array_map('strval', $line))) === '') {
                continue;
            }

            $uid = (int) ($line[$idx['uid']] ?? 0);
            $cid = (int) ($line[$idx['cid']] ?? 0);
            $status = trim((string) ($line[$idx['status']] ?? ''));
            $leftRaw = trim((string) ($line[$idx['left_after_block']] ?? ''));

            if ($uid <= 0) {
                $errors[] = "строка {$lineNo}: uid не число";

                continue;
            }
            if ($cid <= 0) {
                $errors[] = "строка {$lineNo}: cid не число";

                continue;
            }
            if (! in_array($status, self::ALLOWED, true)) {
                $errors[] = "строка {$lineNo}: статус «{$status}» не разрешён (только ".implode(' / ', self::ALLOWED).')';

                continue;
            }
            if (Course::find($cid) === null) {
                $errors[] = "строка {$lineNo}: курса {$cid} нет";

                continue;
            }
            if ($leftRaw !== '' && ((int) $leftRaw <= 0)) {
                $errors[] = "строка {$lineNo}: блок выхода «{$leftRaw}» не положительное число";

                continue;
            }

            $rows[] = [
                'uid' => $uid,
                'cid' => $cid,
                'status' => $status,
                'left' => $leftRaw === '' ? null : (int) $leftRaw,
            ];
        }
        fclose($fh);

        return [$rows, $errors];
    }

    /**
     * Журнал — единственный след того, кто и когда снял долг. В репозиторий он
     * не попадает: там ФИО и суммы.
     *
     * @param  list<array<string, mixed>>  $changes
     * @param  list<array<string, mixed>>  $skips
     */
    private function writeJournal(array $changes, array $skips): string
    {
        $dir = (string) ($this->option('journal') ?: storage_path('app/debts-status-batch'));
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $file = $dir.'/'.now()->format('Y-m-d_His').'.json';
        file_put_contents($file, json_encode([
            'applied_at' => now()->toIso8601String(),
            'changes' => $changes,
            'skips' => $skips,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return $file;
    }
}
