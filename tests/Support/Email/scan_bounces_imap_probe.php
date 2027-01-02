<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Support\Facades\Log;
use RuntimeException;

// These names exist only in the subprocess launched by ScanBouncesTimeoutTest.
// The real IMAP functions are disabled there, including on hosts with ext-imap.
const IMAP_OPENTIMEOUT = 101;
const IMAP_READTIMEOUT = 102;
const OP_READONLY = 103;

final class ScanBouncesProbeState
{
    public static array $events = [];
}

function extension_loaded(string $extension): bool
{
    return $extension === 'imap';
}

function config(string $key): string|int
{
    return match ($key) {
        'mail.bounce_scan.host' => 'fixture.invalid',
        'mail.bounce_scan.username' => 'fixture',
        'mail.bounce_scan.password' => '',
        'mail.bounce_scan.open_timeout_seconds' => 4,
        'mail.bounce_scan.read_timeout_seconds' => 9,
        default => throw new RuntimeException('Unexpected config read: '.$key),
    };
}

function imap_timeout(int $type, int $seconds): bool
{
    ScanBouncesProbeState::$events[] = ['timeout', $type, $seconds];

    return true;
}

function imap_open(string $host, string $username, string $password, int $flags): false
{
    ScanBouncesProbeState::$events[] = ['open', $flags];

    return false;
}

if (function_exists('imap_open') || function_exists('imap_timeout')) {
    throw new RuntimeException('Native IMAP must be disabled in this probe.');
}

require dirname(__DIR__, 2).'/bootstrap_worktree.php';

Log::swap(new class
{
    public function error(string $message, array $context): void
    {
        ScanBouncesProbeState::$events[] = ['logged failure', $message];
    }
});

$probe = new class extends ScanBounces
{
    /** @return list<string> */
    public function scan(): array
    {
        return $this->scanMailbox();
    }
};

$bounces = $probe->scan();

fwrite(STDOUT, json_encode([
    'events' => ScanBouncesProbeState::$events,
    'bounces' => $bounces,
], JSON_THROW_ON_ERROR).PHP_EOL);
