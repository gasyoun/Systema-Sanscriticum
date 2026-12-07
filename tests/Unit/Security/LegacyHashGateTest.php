<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use LegacyHashCallGate;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3).'/scripts/check_legacy_hash_calls.php';

/**
 * Positive/negative controls for the fail-closed legacy-hash gate.
 *
 * The gate's own --selftest covers the same matrix as a CLI; these tests keep
 * the refusal honest inside the normal PHPUnit suite and pin the committed
 * allow-list to the current tree (a drifted entry fails the build).
 */
class LegacyHashGateTest extends TestCase
{
    private string $tempRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'legacy-hash-gate-test-'.bin2hex(random_bytes(6));
        mkdir($this->tempRoot.'/app', 0777, true);
        mkdir($this->tempRoot.'/config', 0777, true);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tempRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->tempRoot);

        parent::tearDown();
    }

    public function test_positive_control_ignores_sha256_comments_and_method_names(): void
    {
        $code = <<<'PHP'
<?php
$value = hash('sha256', 'ok');
$service->md5('method name, not a call');
// sha1('comment, not a call');
/** md5('docblock, not a call'); */
$literal = 'sha1(not a call)';
PHP;

        $this->assertSame([], LegacyHashCallGate::scanCode($code));
        $this->assertSame(0, LegacyHashCallGate::run($this->tempRoot, $this->allowlist([]), true));
    }

    public function test_negative_control_detects_every_legacy_call_form_with_line_numbers(): void
    {
        $code = <<<'PHP'
<?php
$a = md5('x');
$b = sha1('y');
$c = hash('md5', 'z');
$d = hash('sha1', 'w');
$e = hash_hmac('md5', 'm', 'k');
$f = hash_hmac('sha1', 'm', 'k');
PHP;

        $this->assertSame([
            ['line' => 2, 'kind' => 'md5'],
            ['line' => 3, 'kind' => 'sha1'],
            ['line' => 4, 'kind' => 'hash:md5'],
            ['line' => 5, 'kind' => 'hash:sha1'],
            ['line' => 6, 'kind' => 'hmac:md5'],
            ['line' => 7, 'kind' => 'hmac:sha1'],
        ], LegacyHashCallGate::scanCode($code));
    }

    public function test_new_legacy_call_is_refused_with_exit_code_one(): void
    {
        $this->put('app/NewCall.php', "<?php\n\$x = md5('new code');\n");

        $this->assertSame(1, LegacyHashCallGate::run($this->tempRoot, $this->allowlist([]), true));

        $findings = LegacyHashCallGate::scanTree($this->tempRoot);
        $this->assertSame([['path' => 'app/NewCall.php', 'line' => 2, 'kind' => 'md5']], $findings);
    }

    public function test_reasoned_allowlist_admits_only_the_pinned_exception(): void
    {
        $this->put('app/Legacy.php', "<?php\n\$x = md5('legacy');\n");
        $allowlist = $this->allowlist([
            ['path' => 'app/Legacy.php', 'kind' => 'md5', 'expected' => 1, 'reason' => 'Legacy key retained for a documented migration.'],
        ]);

        $this->assertSame(0, LegacyHashCallGate::run($this->tempRoot, $allowlist, true));
        $this->assertSame(1, LegacyHashCallGate::run($this->tempRoot, $this->allowlist([]), true));
    }

    public function test_missing_reason_and_missing_allowlist_fail_closed(): void
    {
        $this->put('app/Legacy.php', "<?php\n\$x = sha1('legacy');\n");

        $noReason = $this->put('no-reason.json', '{"version":1,"entries":[{"path":"app/Legacy.php","kind":"sha1","expected":1,"reason":""}]}');
        $this->assertSame(2, LegacyHashCallGate::run($this->tempRoot, $noReason, true));
        $this->assertSame(2, LegacyHashCallGate::run($this->tempRoot, $this->tempRoot.'/missing.json', true));

        $invalidJson = $this->put('invalid.json', '{not json');
        $this->assertSame(2, LegacyHashCallGate::run($this->tempRoot, $invalidJson, true));
    }

    public function test_stale_allowlist_count_is_refused(): void
    {
        $this->put('app/Legacy.php', "<?php\n\$x = md5('legacy');\n");
        $stale = $this->allowlist([
            ['path' => 'app/Legacy.php', 'kind' => 'md5', 'expected' => 2, 'reason' => 'Deliberately wrong count for the negative control.'],
        ]);

        $this->assertSame(1, LegacyHashCallGate::run($this->tempRoot, $stale, true));
    }

    public function test_committed_allowlist_matches_the_current_tree(): void
    {
        $root = dirname(__DIR__, 3);

        $this->assertSame(0, LegacyHashCallGate::run($root, $root.'/scripts/legacy_hash_allowlist.json', true));
    }

    /**
     * @param  list<array{path: string, kind: string, expected: int, reason: string}>  $entries
     */
    private function allowlist(array $entries): string
    {
        return $this->put('allowlist.json', json_encode(['version' => 1, 'entries' => $entries], JSON_THROW_ON_ERROR));
    }

    private function put(string $relative, string $contents): string
    {
        $path = $this->tempRoot.'/'.$relative;
        file_put_contents($path, $contents);

        return $path;
    }
}
