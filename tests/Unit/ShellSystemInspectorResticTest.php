<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ServerGuards\ShellSystemInspector;
use ReflectionMethod;
use Tests\TestCase;

/**
 * H6905: живость restic-SFTP ноги читается из журнала её прогонов.
 *
 * Почему отдельный тест на приватный парсер: backupDestinations() обходит
 * настоящие диски (WebDAV в CI недоступен и медленный), а проверяемое здесь —
 * ровно разбор журнала. Журнала нет или в нём нет успешной строки — строки
 * назначения НЕТ: зелёное без данных не заявляем.
 */
class ShellSystemInspectorResticTest extends TestCase
{
    private ?string $log = null;

    protected function tearDown(): void
    {
        if ($this->log !== null) {
            @unlink($this->log);
        }
        parent::tearDown();
    }

    private function withLog(string $body): ShellSystemInspector
    {
        $path = tempnam(sys_get_temp_dir(), 'restic-log-');
        $this->assertNotFalse($path);
        file_put_contents($path, $body);
        $this->log = $path;
        config(['server_guards.restic_backup_log' => $path]);

        return new ShellSystemInspector;
    }

    private function resticRow(ShellSystemInspector $inspector): ?array
    {
        $method = new ReflectionMethod($inspector, 'resticOffsiteDestination');

        /** @var array{disk: string, reachable: bool, newestAt: int, newestBytes: int|null}|null $row */
        $row = $method->invoke($inspector);

        return $row;
    }

    public function test_the_newest_successful_run_defines_the_offsite_freshness(): void
    {
        $inspector = $this->withLog(<<<'LOG'
2026-10-17T09:34:16Z lane=systema dest=sftp size_sanity=OK
2026-10-17T09:34:17Z run_complete overall_rc=0 systema=OK samudra=OK sftp=OK s3=SKIP
2026-10-17T10:31:46Z run_complete overall_rc=0 systema=OK samudra=OK sftp=OK s3=SKIP
2026-10-17T11:32:31Z run_complete overall_rc=0 systema=OK samudra=OK sftp=OK s3=SKIP
LOG);

        $row = $this->resticRow($inspector);

        $this->assertNotNull($row);
        $this->assertSame(ShellSystemInspector::RESTIC_OFFSITE_DISK, $row['disk']);
        $this->assertTrue($row['reachable']);
        $this->assertSame(strtotime('2026-10-17T11:32:31Z'), $row['newestAt']);
        // restic-снапшот атомарен: размер не измеряем, иначе порог
        // BACKUP_MIN_ARCHIVE_MB (класс 11-МиБ обрезков) красил бы живую ногу.
        $this->assertNull($row['newestBytes']);
    }

    public function test_a_failed_run_does_not_count_as_offsite_freshness(): void
    {
        $inspector = $this->withLog(<<<'LOG'
2026-10-17T09:34:17Z run_complete overall_rc=0 systema=OK samudra=OK sftp=OK s3=SKIP
2026-10-17T10:31:46Z run_complete overall_rc=2 systema=FAIL samudra=OK sftp=FAIL s3=SKIP
2026-10-17T11:32:31Z run_fail:systema dest=sftp
LOG);

        $row = $this->resticRow($inspector);

        $this->assertNotNull($row);
        $this->assertSame(strtotime('2026-10-17T09:34:17Z'), $row['newestAt'], 'последняя УСПЕШНАЯ строка, а не последняя вообще');
    }

    public function test_ambiguous_or_impossible_records_cannot_refresh_offsite(): void
    {
        $row = $this->resticRow($this->withLog(<<<'LOG'
2026-10-17T09:34:17Z run_complete overall_rc=0 systema=OK
2026-10-17T10:00:00Z run_complete other_systema=OK systema=FAIL
2026-10-17T11:00:00Z run_complete systema=OK_PARTIAL
2026-10-17T12:00:00Z run_complete_retry systema=OK
2026-10-17T13:00:00Z run_complete systema=OK systema=FAIL
2099-01-01T00:00:00Z run_complete systema=OK
tomorrow run_complete systema=OK
LOG));
        $this->assertSame(strtotime('2026-10-17T09:34:17Z'), $row['newestAt'] ?? null);
    }

    public function test_only_exact_completion_tokens_and_valid_dates_count(): void
    {
        $row = $this->resticRow($this->withLog(<<<'LOG'
2026-10-17T10:00:00Z run_complete other_systema=OK systema=FAIL
2026-10-17T11:00:00Z run_complete systema=OK_PARTIAL
2026-10-17T12:00:00Z run_complete_retry systema=OK
2026-10-17T13:00:00Z run_complete systema=OK systema=FAIL
2026-02-31T12:00:00Z run_complete systema=OK
LOG));
        $this->assertNull($row);
    }

    public function test_an_empty_journal_yields_no_destination(): void
    {
        $inspector = $this->withLog('');

        $this->assertNull($this->resticRow($inspector), 'пустой журнал — не доказательство живости');
    }

    public function test_only_failures_yield_no_destination(): void
    {
        $inspector = $this->withLog(<<<'LOG'
2026-10-17T10:31:46Z run_complete overall_rc=2 systema=FAIL samudra=OK sftp=FAIL s3=SKIP
2026-10-17T11:32:31Z run_fail:systema dest=sftp
LOG);

        $this->assertNull($this->resticRow($inspector));
    }

    public function test_a_missing_journal_yields_no_destination(): void
    {
        config(['server_guards.restic_backup_log' => sys_get_temp_dir().'/restic-log-that-does-not-exist-'.getmypid()]);

        $this->assertNull($this->resticRow(new ShellSystemInspector));
    }

    /**
     * 01-12-2026: нога переехала с SFTP на Google Drive, журнал перестал
     * содержать `sftp=OK`. Прежний жёсткий маркер не находил ни одной строки,
     * и guard девять суток заявлял «нет живого off-site» при исправной
     * доставке. Тест пинует РЕАЛЬНЫЙ формат прода, а не только старый.
     */
    public function test_the_current_gdrive_run_complete_counts_as_a_live_offsite_leg(): void
    {
        $inspector = $this->withLog(<<<'LOG'
2026-12-01T03:37:57Z lane=samudra dest=gdrive backup=OK
2026-12-01T03:38:01Z lane=systema dest=gdrive size_sanity=OK
2026-12-01T03:38:06Z lane=s3 dest=s3 status=SKIP reason=no-/root/.restic-s3.env
2026-12-01T03:38:06Z run_complete overall_rc=0 systema=OK samudra=OK s3=SKIP
LOG);

        $row = $this->resticRow($inspector);

        $this->assertNotNull($row, 'прогон с systema=OK и живой ногой gdrive обязан считаться доставкой');
        $this->assertTrue($row['reachable']);
        $this->assertSame(strtotime('2026-12-01T03:38:06Z'), $row['newestAt']);
    }

    /**
     * Обратная сторона: лейн не доехал — доставки нет, даже если остальные OK.
     * Именно так выглядит упавший restic systema-лейна: снапшот папки не лёг,
     * а s3 при этом штатно SKIP.
     */
    public function test_a_failed_lane_is_not_a_live_offsite_leg(): void
    {
        $inspector = $this->withLog(<<<'LOG'
2026-12-01T03:38:06Z run_complete overall_rc=1 systema=FAIL samudra=OK s3=SKIP
LOG);

        $this->assertNull($this->resticRow($inspector));
    }
}
