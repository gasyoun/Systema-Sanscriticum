<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

final class BackupCapacityTest extends TestCase
{
    private const ZIP = 'Weekly/2026-12-28-02-00-00.zip';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Europe/Moscow')->setDate(2026, 12, 29)->setTime(12, 0));
        $local = Storage::fake('local');
        $local->makeDirectory('Weekly');
        $local->makeDirectory('stage');
        $local->put('spec', "TAMPER_DISK_MAX_PCT=85\nBACKUP_MAX_AGE_DAYS=8\nBACKUP_MIN_ARCHIVE_MB=0\n");
        config([
            'filesystems.disks.local.root' => $local->path(''),
            'backup.backup.name' => 'Weekly',
            'backup.backup.temporary_directory' => $local->path('stage'),
            'backup.backup.password' => null,
            'backup.backup.split_upload.defer_upload' => false,
            'backup.backup.split_upload.max_part_mb' => 20,
            'server_guards.spec_path' => $local->path('spec'),
            'storage_watch.min_free_disk_mb' => 0,
        ]);
        Process::preventStrayProcesses();
        $this->volume('4096 1100 257 157');
    }

    public function test_creation_peak_at_limit_uses_available_blocks_and_never_touches_remote(): void
    {
        $local = Storage::disk('local');
        $this->archive();
        $local->put('Weekly/2026-12-27-02-00-00.zip', 'older');
        $local->put('Weekly/2026-12-29-03-00-00.part-01-of-02.zip', 'not a ZIP');
        $local->put('Weekly/2026-12-32-02-00-00.zip', 'invalid date');
        $local->put('stage/temp/leftover', str_repeat('x', 8192));
        $before = $local->allFiles();
        $hash = hash_file('sha256', $local->path(self::ZIP));
        $resolved = 0;
        Storage::extend('counted', function () use (&$resolved, $local) {
            $resolved++;

            return $local;
        });
        foreach (['yandex_disk', 'yandex_disk_readonly_probe'] as $disk) {
            config(["filesystems.disks.{$disk}.driver" => 'counted']);
            Storage::forgetDisk($disk);
        }

        // 843 used + 157 available (100 reserved). 4 snapshot blocks + ZIP + dump + manifest.
        $this->assertSame(0, Artisan::call('backup:capacity'));
        $output = Artisan::output();
        $this->assertStringContainsString('WITHIN_LIMIT', $output);
        $this->assertStringContainsString('28672 байт', $output);
        $this->assertStringContainsString('614400 байт', $output);
        $this->assertStringContainsString('85%', $output);
        $this->assertStringNotContainsString('private', $output);
        $this->assertStringNotContainsString('Weekly', $output);
        $this->assertSame(0, $resolved);
        $this->assertSame($before, $local->allFiles());
        $this->assertSame($hash, hash_file('sha256', $local->path(self::ZIP)));
        Process::assertRanInOrder([['stat', '-f', '-c', '%i %S %b %f %a', '--', '/', $local->path('stage'), $local->path('Weekly')]]);
    }

    public function test_copy_peak_includes_one_inline_chunk_not_the_released_snapshots(): void
    {
        // A stored member makes a three-block ZIP. 2 original blocks (SQL + manifest),
        // 2 ZIPs and at most one three-block upload buffer; the four snapshots are gone.
        $this->archive('stored');
        $this->assertSame(1, Artisan::call('backup:capacity'));
        $this->assertStringContainsString('45056 байт', Artisan::output());

        config(['backup.backup.split_upload.defer_upload' => true]);
        $this->assertSame(1, Artisan::call('backup:capacity'));
        $this->assertStringContainsString('36864 байт', Artisan::output());
    }

    public function test_uses_the_configured_limit_not_a_constant(): void
    {
        $this->archive();
        Storage::disk('local')->put('spec', "TAMPER_DISK_MAX_PCT=80\nBACKUP_MAX_AGE_DAYS=8\nBACKUP_MIN_ARCHIVE_MB=0\n");
        $this->assertSame(1, Artisan::call('backup:capacity'));
        $this->assertStringContainsString('порог 80%', Artisan::output());
    }

    public function test_one_block_over_limit_is_not_a_full_disk(): void
    {
        $this->archive();
        $this->volume('4096 1100 256 156');
        $this->assertSame(1, Artisan::call('backup:capacity'));
        $output = Artisan::output();
        $this->assertStringContainsString('OVER_LIMIT: пик 86%', $output);
        $this->assertStringContainsString('4096 байт', $output);
        $this->assertStringNotContainsString('NO_SPACE', $output);
    }

    public function test_reports_actual_shortfall_separately(): void
    {
        $this->archive();
        $this->volume('4096 1100 105 5');
        $this->assertSame(1, Artisan::call('backup:capacity'));
        $output = Artisan::output();
        $this->assertStringContainsString('NO_SPACE', $output);
        $this->assertStringContainsString('8192 байт', $output);
        $this->assertStringNotContainsString('101%', $output);
    }

    public function test_respects_free_space_floor_even_below_percentage_limit(): void
    {
        $this->archive();
        config(['storage_watch.min_free_disk_mb' => 1]);
        $this->assertSame(1, Artisan::call('backup:capacity'));
        $this->assertStringContainsString('LOW_RESERVE', Artisan::output());
    }

    #[DataProvider('badInputs')]
    public function test_unreliable_forecast_is_unknown_not_a_fallback(string $case): void
    {
        $local = Storage::disk('local');
        if ($case !== 'missing') {
            $this->archive($case);
        }
        switch ($case) {
            case 'corrupt':
                $local->put('Weekly/2026-12-29-03-00-00.zip', 'private');
                break;
            case 'future':
                $this->travelTo(now()->subDays(2));
                break;
            case 'stale':
                $this->travelTo(now()->addDays(7));
                break;
            case 'small':
                $local->put('spec', "TAMPER_DISK_MAX_PCT=85\nBACKUP_MAX_AGE_DAYS=8\nBACKUP_MIN_ARCHIVE_MB=40\n");
                break;
            case 'bad spec':
                $local->put('spec', 'private');
                break;
            case 'different volume':
                Process::fake(fn () => Process::result(output: "abcd 4096 1100 257 157\nffee 4096 1100 257 157\nabcd 4096 1100 257 157\n"));
                break;
            case 'stat failure':
                Process::fake(fn () => Process::result(errorOutput: 'private', exitCode: 1));
                break;
            case 'bad counters':
                $this->volume('4096 1100 200 300');
                break;
            case 'missing stage':
                config(['backup.backup.temporary_directory' => $local->path('missing')]);
                break;
        }

        $this->assertSame(2, Artisan::call('backup:capacity'));
        $output = Artisan::output();
        $this->assertStringContainsString('UNKNOWN', $output);
        $this->assertStringNotContainsString('WITHIN_LIMIT', $output);
        $this->assertStringNotContainsString('private', $output);
        $this->assertStringNotContainsString('Weekly', $output);
        $this->assertDirectoryDoesNotExist($local->path('missing'));
    }

    public static function badInputs(): iterable
    {
        foreach (['missing', 'future', 'stale', 'small', 'corrupt', 'no dump', 'dump only', 'empty dump',
            'bad spec', 'different volume', 'stat failure', 'bad counters', 'missing stage'] as $case) {
            yield $case => [$case];
        }
    }

    private function volume(string $blocks): void
    {
        Process::fake(fn () => Process::result(output: str_repeat("abcd {$blocks}\n", 3)));
    }

    private function archive(string $case = ''): void
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path(self::ZIP), ZipArchive::CREATE));
        $zip->addEmptyDir('dir');
        $password = bin2hex(random_bytes(16));
        $files = $case === 'dump only' ? [] : ['private' => $case === 'stored' ? 8000 : 4097, 'tiny' => 1];
        if ($case !== 'no dump') {
            $files['db-dumps/mysql-fixture.sql'] = $case === 'empty dump' ? 0 : 1;
        }
        foreach ($files as $name => $size) {
            $zip->addFromString($name, str_repeat('x', $size));
            $zip->setCompressionName($name, $case === 'stored' ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE);
            $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password);
        }
        $this->assertTrue($zip->close());
    }
}
