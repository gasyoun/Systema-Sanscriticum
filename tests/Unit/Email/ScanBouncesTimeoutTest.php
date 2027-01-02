<?php

declare(strict_types=1);

namespace Tests\Unit\Email;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class ScanBouncesTimeoutTest extends TestCase
{
    public function test_both_timeouts_are_configured_before_a_failed_imap_connect(): void
    {
        // No Laravel app, .env, mailbox, or network is involved. Disable the
        // native functions even if this machine happens to have ext-imap.
        $process = new Process([
            PHP_BINARY,
            '-d',
            'disable_functions=imap_open,imap_timeout,imap_search,imap_headerinfo,imap_close',
            'tests/Support/Email/scan_bounces_imap_probe.php',
        ], dirname(__DIR__, 3), timeout: 10);

        $process->mustRun();

        $this->assertSame([
            'events' => [
                ['timeout', 101, 4],
                ['timeout', 102, 9],
                ['open', 103],
                ['logged failure', 'mail:scan-bounces: IMAP connection failed.'],
            ],
            'bounces' => [],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
