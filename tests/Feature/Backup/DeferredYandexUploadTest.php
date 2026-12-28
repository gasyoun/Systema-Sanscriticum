<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Listeners\Backup\SplitUploadToYandex;
use App\Support\Backup\DeferredYandexUpload;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\Config\Config;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Notifications\EventHandler;
use Tests\TestCase;
use ZipArchive;

class DeferredYandexUploadTest extends TestCase
{
    private const STEM = 'TestApp/2026-12-28-02-00-00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 28)->setTime(2, 0));
        Storage::fake('local');
        Storage::fake('yandex_disk');
        $fixture = Storage::fake('weekly_fixture');
        Process::preventStrayProcesses();
        Process::fake();
        config([
            'backup.backup.name' => 'TestApp',
            'backup.backup.source.files.include' => [$fixture->path('member.bin')],
            'backup.backup.source.files.exclude' => [],
            'backup.backup.source.files.relative_path' => $fixture->path(''),
            'backup.backup.source.databases' => [],
            'backup.backup.destination.disks' => ['local'],
            'backup.backup.temporary_directory' => $fixture->path('staging'),
            'backup.backup.password' => bin2hex(random_bytes(16)),
            'backup.backup.encryption' => 'default',
            'backup.backup.split_upload.disk' => 'yandex_disk',
            'backup.backup.split_upload.max_part_mb' => 1,
            'backup.backup.split_upload.fresh_list' => false,
            'backup.backup.split_upload.resume_budget_seconds' => 900,
            'backup.backup.split_upload.defer_upload' => true,
        ]);
    }

    private function backup(int $bytes = 2097275): string
    {
        $fixture = Storage::disk('weekly_fixture');
        $fixture->put('member.bin', random_bytes($bytes));
        $this->app->forgetInstance(Config::class);
        try {
            $code = Artisan::call('backup:run', [
                '--config' => 'backup', '--only-files' => true, '--only-to-disk' => 'local',
                '--disable-notifications' => true,
            ]);
            $this->assertSame(0, $code, Artisan::output());
        } finally {
            EventHandler::enable();
        }
        $this->assertDirectoryDoesNotExist($fixture->path('staging/temp'));
        $path = Storage::disk('local')->path(self::STEM.'.zip');
        $this->assertFileExists($path);

        return $path;
    }

    public function test_run_only_writes_locally_then_hourly_resume_starts_from_zero(): void
    {
        $remote = Storage::disk('yandex_disk');
        $resolved = 0;
        Storage::extend('counted', function () use (&$resolved, $remote) {
            $resolved++;

            return $remote;
        });
        config(['filesystems.disks.yandex_disk.driver' => 'counted']);
        Storage::forgetDisk('yandex_disk');

        $path = $this->backup();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::RDONLY));
        $this->assertSame(ZipArchive::EM_AES_256, $zip->statIndex(0)['encryption_method']);
        $zip->close();
        $hash = hash_file('sha256', $path);
        $this->assertSame(0, $resolved, 'backup:run must not even resolve WebDAV');
        $this->assertNull(Context::getHidden(DeferredYandexUpload::SOURCE));
        $this->assertSame([self::STEM.'.zip'], Storage::disk('local')->files('TestApp'));
        Process::assertNothingRan();
        $this->assertSame([], $remote->allFiles());

        $this->assertSame(0, Artisan::call('backup:resume-yandex-parts'));
        $this->assertSame(1, $resolved);
        $this->assertCount(3, $remote->allFiles());
        $joined = '';
        foreach (['01', '02', '03'] as $index) {
            $joined .= $remote->get(self::STEM.".part-{$index}-of-03.zip");
        }
        $this->assertSame($hash, hash('sha256', $joined));
        $this->assertSame($hash, hash_file('sha256', $path));
        $this->assertSame([self::STEM.'.zip'], Storage::disk('local')->files('TestApp'));
    }

    public function test_lagging_listing_defers_duplicate_puts_without_declaring_success(): void
    {
        $this->backup(4096);
        $remote = $this->trackedRemote();
        config(['backup.backup.split_upload.fresh_list' => true]);
        Process::fake(fn () => Process::result(output: ''));
        Log::spy();
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame([self::STEM.'.zip'], $remote->writes);
        $this->travel(1)->hour();
        Artisan::call('backup:resume-yandex-parts');
        $this->assertCount(1, $remote->writes);
        Log::shouldNotHaveReceived('info', ['split-upload: докатка завершена, неполных групп не осталось']);

        // A 2xx without persistence must not hold the request forever.
        $this->travel(2)->hours();
        Artisan::call('backup:resume-yandex-parts');
        $this->assertCount(2, $remote->writes);
        config(['backup.backup.split_upload.fresh_list' => false]);
        Artisan::call('backup:resume-yandex-parts');
        Log::shouldHaveReceived('info')->with('split-upload: докатка завершена, неполных групп не осталось')->once();
        $this->assertSame([], $remote->deletes);
    }

    public function test_resume_respects_budget_and_never_touches_other_archives(): void
    {
        $local = Storage::disk('local');
        $remote = $this->trackedRemote();
        $other = 'TestApp/2026-12-29-02-00-00.zip';
        $old = 'TestApp/2026-10-12-02-00-00.part-01-of-02.zip';
        $local->put($other, 'still being written');
        $remote->put($old, 'preserve');
        $path = $this->backup();
        $local->put($other, file_get_contents($path)); // AES but no successful local event for this stem.
        config(['backup.backup.split_upload.resume_budget_seconds' => 60]);
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame([], $remote->writes);

        config(['backup.backup.split_upload.resume_budget_seconds' => 900]);
        $remote->secondsPerPut = 500;
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame([self::STEM.'.part-03-of-03.zip'], $remote->writes);
        $remote->secondsPerPut = 0;
        Artisan::call('backup:resume-yandex-parts');
        Artisan::call('backup:resume-yandex-parts');
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame([
            self::STEM.'.part-03-of-03.zip', self::STEM.'.part-02-of-03.zip', self::STEM.'.part-01-of-03.zip',
        ], $remote->writes);
        $this->assertSame('preserve', $remote->get($old));
        $this->assertSame([], $remote->deletes);
    }

    public function test_failed_listing_and_failed_write_keep_the_zero_part_request(): void
    {
        $path = $this->backup(2048);
        $remote = $this->trackedRemote();
        config(['backup.backup.split_upload.fresh_list' => true]);
        Process::fake(fn () => Process::result(exitCode: 1));
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame([], $remote->writes);
        Process::fake(fn () => Process::result(output: basename(self::STEM).'.zip'));
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame([], $remote->writes, 'A broken listing is not an empty directory');
        config(['backup.backup.split_upload.fresh_list' => false]);
        $remote->failWrite = true;
        Artisan::call('backup:resume-yandex-parts');
        $this->assertCount(1, $remote->writes);
        $this->assertSame([], $remote->allFiles());
        $remote->failWrite = false;
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame(file_get_contents($path), $remote->get(self::STEM.'.zip'));
        $this->assertSame([], $remote->deletes);
    }

    public function test_unencrypted_zip_is_not_sent_even_with_password_configured(): void
    {
        config(['backup.backup.encryption' => 'none']);
        $remote = $this->trackedRemote();
        $path = $this->backup(2048);
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame([], $remote->writes);
        $this->assertFileExists($path);
    }

    public function test_partial_group_does_not_bypass_a_stale_receipt_or_password_gate(): void
    {
        $path = $this->backup();
        $remote = $this->trackedRemote();
        $bytes = file_get_contents($path);
        $remote->put(self::STEM.'.part-03-of-03.zip', substr($bytes, 2097152));
        $password = config('backup.backup.password');
        config(['backup.backup.password' => '']);
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame([], $remote->writes);
        config(['backup.backup.password' => $password]);
        file_put_contents($path, str_repeat('x', strlen($bytes)));
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame([], $remote->writes);
        $this->assertSame([], $remote->deletes);
    }

    public function test_marker_write_failure_keeps_local_copy_and_reports_the_error(): void
    {
        $remote = $this->trackedRemote();
        File::partialMock()->shouldReceive('replace')->once()->andThrow(new \RuntimeException('disk full'));
        Log::spy();
        $this->backup(4096);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $context['exception'] === 'disk full');
        $this->assertSame([], $remote->writes);
        $this->assertSame([], $remote->deletes);
    }

    public function test_source_changed_during_listing_is_not_sent(): void
    {
        $path = $this->backup(4096);
        $remote = $this->trackedRemote();
        config(['backup.backup.split_upload.fresh_list' => true]);
        Process::fake(function ($process) use ($path) {
            if (in_array('backup:list-yandex-parts', (array) $process->command, true)) {
                file_put_contents($path, str_repeat('x', filesize($path)));
            }

            return Process::result(output: '');
        });
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame('x', file_get_contents($path, length: 1));
        $this->assertSame([], $remote->writes);
        $this->assertSame([], $remote->deletes);
    }

    public function test_each_part_must_come_from_the_checked_local_file(): void
    {
        $path = $this->backup();
        $remote = $this->trackedRemote();
        $remote->onFirstWrite = static function () use ($path) {
            touch($path, filemtime($path) + 10);
        };
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame([self::STEM.'.part-03-of-03.zip'], $remote->writes);
        $this->assertSame([], $remote->deletes);
    }

    public function test_resume_is_exclusive_and_the_next_tick_can_acquire_the_lock(): void
    {
        $this->backup(4096);
        $remote = $this->trackedRemote();
        $lock = fopen(Storage::disk('local')->path('TestApp/.webdav/resume.lock'), 'c');
        try {
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            Artisan::call('backup:resume-yandex-parts');
            $this->assertSame([], $remote->writes);
        } finally {
            fclose($lock);
        }
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame([self::STEM.'.zip'], $remote->writes);
    }

    public function test_legacy_partial_groups_require_aes_for_every_file_but_not_for_directories(): void
    {
        $local = Storage::disk('local');
        $remote = $this->trackedRemote();
        foreach (['2026-12-20-02-00-00', '2026-12-21-02-00-00'] as $i => $name) {
            $stem = 'TestApp/'.$name;
            $local->makeDirectory('TestApp');
            $path = $local->path($stem.'.zip');
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path, ZipArchive::CREATE));
            $zip->addEmptyDir('dir');
            $zip->addFromString('dir/member', random_bytes(1100000));
            $zip->setEncryptionName('dir/member', ZipArchive::EM_AES_256, config('backup.backup.password'));
            if ($i === 0) {
                $zip->addFromString('unprotected', 'must not leave local');
            }
            $this->assertTrue($zip->close());
            if ($i === 0) {
                Context::scope(fn () => (new SplitUploadToYandex)->handle(new BackupWasSuccessful('local', 'TestApp')),
                    hidden: [DeferredYandexUpload::SOURCE => $path]);
                $this->assertFalse($local->exists('TestApp/.webdav/'.$name.'.zip.pending'));
            }
            $remote->put($stem.'.part-02-of-02.zip', file_get_contents($path, offset: 1048576));
        }

        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame(['TestApp/2026-12-21-02-00-00.part-01-of-02.zip'], $remote->writes);
        $this->assertSame([], $remote->deletes);
    }

    public function test_changed_layout_and_wrong_remote_size_never_overwrite_existing_parts(): void
    {
        $this->backup();
        $remote = $this->trackedRemote();
        config(['backup.backup.split_upload.max_part_mb' => 2]);
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame([], $remote->writes);
        config(['backup.backup.split_upload.max_part_mb' => 1]);
        $remote->put(self::STEM.'.part-01-of-03.zip', 'wrong size');
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame([], $remote->writes);
        $this->assertSame([], $remote->deletes);
    }

    public function test_missing_source_and_conflicting_totals_leave_the_request_pending(): void
    {
        $path = $this->backup();
        $remote = $this->trackedRemote();
        $remote->put(self::STEM.'.part-01-of-02.zip', file_get_contents($path, length: 1048576));
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame([], $remote->writes);
        $local = Storage::disk('local');
        $this->assertTrue($local->move(self::STEM.'.zip', 'TestApp/aside.zip'));
        config(['backup.backup.split_upload.fresh_list' => true]);
        Process::fake(fn () => Process::result(output: ''));
        Log::spy();
        Artisan::call('backup:resume-yandex-parts');
        $this->assertSame([], $remote->writes);
        $this->assertSame([], $remote->deletes);
        $this->assertTrue($local->exists('TestApp/.webdav/'.basename(self::STEM).'.zip.pending'));
        Log::shouldNotHaveReceived('info', ['split-upload: докатка завершена, неполных групп не осталось']);
    }

    private function trackedRemote(): FilesystemAdapter
    {
        $fake = Storage::disk('yandex_disk');
        $disk = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
        {
            public array $writes = [];

            public array $deletes = [];

            public int $secondsPerPut = 0;

            public bool $failWrite = false;

            public ?\Closure $onFirstWrite = null;

            public function writeStream($path, $resource, array $options = [])
            {
                $this->writes[] = $path;
                if (count($this->writes) === 1 && $this->onFirstWrite) {
                    ($this->onFirstWrite)();
                }
                Carbon::setTestNow(now()->addSeconds($this->secondsPerPut));
                if ($this->failWrite) {
                    return false;
                }

                return parent::writeStream($path, $resource, $options);
            }

            public function delete($paths)
            {
                $this->deletes[] = $paths;

                return parent::delete($paths);
            }
        };
        Storage::set('yandex_disk', $disk);

        return $disk;
    }
}
