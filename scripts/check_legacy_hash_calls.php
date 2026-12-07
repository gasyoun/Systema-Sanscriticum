<?php

declare(strict_types=1);

/**
 * Fail-closed gate: no NEW legacy hash calls in app/ or config/.
 *
 * Refused condition (PQC inventory §2/§5, 05-12/06-12-2026): a direct
 * md5()/sha1() call, or hash('md5'|'sha1', …) / hash_hmac('md5'|'sha1', …),
 * anywhere under app/ or config/ unless it is listed with a written reason
 * in scripts/legacy_hash_allowlist.json.
 *
 * Detection is token-based (token_get_all): comments, docblocks, string
 * literals, method names ($obj->md5()) and declarations are not calls.
 * Whitespace is ignored when resolving the following '('.
 *
 * Fail-closed by design: a missing/unreadable allow-list, invalid JSON,
 * missing scanned directory, unreadable PHP file, or an allow-list entry
 * without a reason REFUSE. There is no env escape hatch: an exception is a
 * committed, reasoned, count-pinned entry in the allow-list.
 *
 * Exit codes: 0 = pass, 1 = check failure (unapproved call or allow-list
 * drift), 2 = fail-closed error (gate could not prove its own input).
 *
 * Local:  php scripts/check_legacy_hash_calls.php
 *         php scripts/check_legacy_hash_calls.php --selftest
 * CI:     .github/workflows/ci.yml, php-tests job (before composer install).
 */
final class LegacyHashCallGate
{
    /** @var list<string> */
    private const ROOTS = ['app', 'config'];

    /** @var array<string, string> kind => human label */
    private const KINDS = [
        'md5' => 'md5()',
        'sha1' => 'sha1()',
        'hash:md5' => "hash('md5', …)",
        'hash:sha1' => "hash('sha1', …)",
        'hmac:md5' => "hash_hmac('md5', …)",
        'hmac:sha1' => "hash_hmac('sha1', …)",
    ];

    /** @var array<int, int> token ids that make a T_STRING a method/declaration, not a function call */
    private const NON_FUNCTION_PREDECESSORS = [
        T_OBJECT_OPERATOR,
        T_NULLSAFE_OBJECT_OPERATOR,
        T_DOUBLE_COLON,
        T_FUNCTION,
        T_NEW,
    ];

    /**
     * Scan the tree; every legacy call is a finding, approved or not.
     *
     * @return list<array{path: string, line: int, kind: string}>
     */
    public static function scanTree(string $root): array
    {
        $absolute = realpath($root);
        if ($absolute === false || ! is_dir($absolute)) {
            throw new RuntimeException("REFUSE: scan root missing or not a directory: {$root}");
        }

        $files = [];
        foreach (self::ROOTS as $relativeRoot) {
            $directory = $absolute.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativeRoot);
            if (! is_dir($directory)) {
                throw new RuntimeException("REFUSE: scan root missing: {$relativeRoot}");
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ($iterator as $file) {
                /** @var SplFileInfo $file */
                if (! $file->isFile() || strtolower($file->getExtension()) !== 'php') {
                    continue;
                }

                $path = $file->getPathname();
                $relative = $relativeRoot.'/'.str_replace('\\', '/', substr($path, strlen($directory) + 1));
                $files[$relative] = $path;
            }
        }

        ksort($files);

        $findings = [];
        foreach ($files as $relative => $path) {
            $code = @file_get_contents($path);
            if ($code === false) {
                throw new RuntimeException("REFUSE: unreadable PHP file: {$relative}");
            }

            foreach (self::scanCode($code) as $finding) {
                $findings[] = ['path' => $relative] + $finding;
            }
        }

        return $findings;
    }

    /**
     * @return list<array{line: int, kind: string}>
     */
    public static function scanCode(string $code): array
    {
        $tokens = [];
        $line = 1;
        foreach (token_get_all($code) as $token) {
            if (is_array($token)) {
                [$id, $text, $tokenLine] = $token;
                $line = $tokenLine;
                $skip = in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
                if (! $skip) {
                    $tokens[] = ['id' => $id, 'text' => $text, 'line' => $line];
                }
                $line += substr_count($text, "\n");

                continue;
            }

            $tokens[] = ['id' => null, 'text' => $token, 'line' => $line];
            $line += substr_count($token, "\n");
        }

        $findings = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $current = $tokens[$i];
            if ($current['id'] !== T_STRING || ! isset($tokens[$i + 1]) || $tokens[$i + 1]['text'] !== '(') {
                continue;
            }

            $name = strtolower($current['text']);
            $previous = $tokens[$i - 1] ?? null;
            if ($previous !== null && self::isNonFunctionPredecessor($previous)) {
                continue;
            }

            if ($name === 'md5' || $name === 'sha1') {
                $findings[] = ['line' => $current['line'], 'kind' => $name];

                continue;
            }

            if ($name !== 'hash' && $name !== 'hash_hmac') {
                continue;
            }

            $algorithmToken = $tokens[$i + 2] ?? null;
            if ($algorithmToken === null || $algorithmToken['id'] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }

            $algorithm = strtolower(trim($algorithmToken['text'], "'\""));
            if ($algorithm !== 'md5' && $algorithm !== 'sha1') {
                continue;
            }

            $findings[] = [
                'line' => $current['line'],
                'kind' => ($name === 'hash' ? 'hash:' : 'hmac:').$algorithm,
            ];
        }

        return $findings;
    }

    /**
     * @param  array{id: int|null, text: string, line: int}  $token
     */
    private static function isNonFunctionPredecessor(array $token): bool
    {
        if ($token['id'] !== null && in_array($token['id'], self::NON_FUNCTION_PREDECESSORS, true)) {
            return true;
        }

        return in_array($token['text'], ['->', '?->', '::'], true);
    }

    /**
     * Load and validate the allow-list. Invalid input is a REFUSE, not a pass.
     *
     * @return array<string, array{path: string, kind: string, expected: int, reason: string}>
     */
    public static function loadAllowlist(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("REFUSE: allow-list missing or unreadable: {$path}");
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("REFUSE: allow-list unreadable: {$path}");
        }

        $data = json_decode($raw, true);
        if (! is_array($data) || ($data['version'] ?? null) !== 1 || ! isset($data['entries']) || ! is_array($data['entries'])) {
            throw new RuntimeException("REFUSE: allow-list JSON invalid (expected version 1 + entries): {$path}");
        }

        $entries = [];
        foreach ($data['entries'] as $entry) {
            if (! is_array($entry)) {
                throw new RuntimeException("REFUSE: malformed allow-list entry in {$path}");
            }

            $entryPath = $entry['path'] ?? null;
            $kind = $entry['kind'] ?? null;
            $expected = $entry['expected'] ?? null;
            $reason = $entry['reason'] ?? null;

            if (! is_string($entryPath) || ! self::isScannablePath($entryPath)) {
                throw new RuntimeException("REFUSE: allow-list entry has an invalid path in {$path}");
            }
            if (! is_string($kind) || ! isset(self::KINDS[$kind])) {
                throw new RuntimeException("REFUSE: allow-list entry has an unknown kind in {$path}");
            }
            if (! is_int($expected) || $expected < 1) {
                throw new RuntimeException("REFUSE: allow-list entry needs a positive integer 'expected' count in {$path}");
            }
            if (! is_string($reason) || strlen(trim($reason)) < 10) {
                throw new RuntimeException("REFUSE: allow-list entry for {$entryPath} ({$kind}) has no written reason");
            }

            $key = self::entryKey($entryPath, $kind);
            if (isset($entries[$key])) {
                throw new RuntimeException("REFUSE: duplicate allow-list entry {$key} in {$path}");
            }

            $entries[$key] = [
                'path' => $entryPath,
                'kind' => $kind,
                'expected' => $expected,
                'reason' => trim($reason),
            ];
        }

        return $entries;
    }

    private static function isScannablePath(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);
        if (str_starts_with($normalized, '/') || str_contains($normalized, '..') || str_contains($normalized, '\\')) {
            return false;
        }

        return str_starts_with($normalized, 'app/') || str_starts_with($normalized, 'config/');
    }

    private static function entryKey(string $path, string $kind): string
    {
        return str_replace('\\', '/', $path).'#'.$kind;
    }

    /**
     * @param  list<array{path: string, line: int, kind: string}>  $findings
     * @param  array<string, array{path: string, kind: string, expected: int, reason: string}>  $entries
     * @return array{unapproved: list<array{path: string, line: int, kind: string}>, stale: list<string>, allowed: int}
     */
    public static function evaluate(array $findings, array $entries): array
    {
        $counts = [];
        foreach ($findings as $finding) {
            $key = self::entryKey($finding['path'], $finding['kind']);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        $unapproved = [];
        foreach ($findings as $finding) {
            if (! isset($entries[self::entryKey($finding['path'], $finding['kind'])])) {
                $unapproved[] = $finding;
            }
        }

        $stale = [];
        foreach ($entries as $key => $entry) {
            $found = $counts[$key] ?? 0;
            if ($found !== $entry['expected']) {
                $stale[] = sprintf(
                    '%s (%s): allow-list expects %d, found %d',
                    $entry['path'],
                    self::KINDS[$entry['kind']],
                    $entry['expected'],
                    $found
                );
            }
        }

        return [
            'unapproved' => $unapproved,
            'stale' => $stale,
            'allowed' => count($findings) - count($unapproved),
        ];
    }

    /**
     * Run the full gate; returns the process exit code (0 / 1 / 2).
     * $quiet suppresses reporting for selftest cases (the status is still asserted).
     */
    public static function run(string $root, string $allowlistPath, bool $quiet = false): int
    {
        try {
            $findings = self::scanTree($root);
            $entries = self::loadAllowlist($allowlistPath);
        } catch (RuntimeException $exception) {
            if (! $quiet) {
                fwrite(STDERR, $exception->getMessage().PHP_EOL);
                fwrite(STDERR, 'RESULT: REFUSE (fail-closed; exit 2)'.PHP_EOL);
            }

            return 2;
        }

        $result = self::evaluate($findings, $entries);
        if (! $quiet) {
            foreach ($result['unapproved'] as $finding) {
                fwrite(STDERR, sprintf(
                    "FAIL: unapproved %s at %s:%d (add a reasoned entry to scripts/legacy_hash_allowlist.json or use hash('sha256'))%s",
                    self::KINDS[$finding['kind']],
                    $finding['path'],
                    $finding['line'],
                    PHP_EOL
                ));
            }
            foreach ($result['stale'] as $message) {
                fwrite(STDERR, 'FAIL: stale allow-list entry '.$message.PHP_EOL);
            }
        }

        if ($result['unapproved'] !== [] || $result['stale'] !== []) {
            if (! $quiet) {
                fwrite(STDERR, sprintf(
                    'RESULT: REFUSE (%d unapproved call(s), %d stale entr%s; exit 1)'.PHP_EOL,
                    count($result['unapproved']),
                    count($result['stale']),
                    count($result['stale']) === 1 ? 'y' : 'ies'
                ));
            }

            return 1;
        }

        if (! $quiet) {
            fwrite(STDOUT, sprintf(
                'Legacy hash gate: PASS (%d approved legacy call(s), 0 unapproved; allow-list: %s)%s',
                $result['allowed'],
                str_replace('\\', '/', $allowlistPath),
                PHP_EOL
            ));
        }

        return 0;
    }

    /**
     * Positive and negative controls for the gate itself. Every case asserts
     * the returned exit code; a gate that never refused cannot pass selftest.
     */
    public static function selftest(): int
    {
        $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'legacy-hash-gate-'.getmypid().'-'.bin2hex(random_bytes(4));
        $failures = 0;

        try {
            self::makeTree($base.'/good', [
                'app/Sha256Only.php' => "<?php\n\$x = hash('sha256', 'ok');\n\$obj->md5('method, not a call');\n// sha1('comment, not a call');\n",
                'config/Sha256Only.php' => "<?php\n\$x = hash('sha256', 'ok');\n",
            ]);
            self::makeTree($base.'/bad', [
                'app/Bad.php' => "<?php\n\$a = md5('x');\n\$b = hash('md5', 'y');\n",
                'config/Bad.php' => "<?php\n\$c = sha1('z');\n\$d = hash_hmac('sha1', 'm', 'k');\n",
            ]);

            $emptyAllowlist = self::writeAllowlist($base.'/empty.json', []);
            $fullAllowlist = self::writeAllowlist($base.'/full.json', [
                ['path' => 'app/Bad.php', 'kind' => 'md5', 'expected' => 1, 'reason' => 'Selftest fixture: legacy key pinned for the positive control.'],
                ['path' => 'app/Bad.php', 'kind' => 'hash:md5', 'expected' => 1, 'reason' => 'Selftest fixture: legacy key pinned for the positive control.'],
                ['path' => 'config/Bad.php', 'kind' => 'sha1', 'expected' => 1, 'reason' => 'Selftest fixture: legacy key pinned for the positive control.'],
                ['path' => 'config/Bad.php', 'kind' => 'hmac:sha1', 'expected' => 1, 'reason' => 'Selftest fixture: legacy key pinned for the positive control.'],
            ]);
            $noReason = self::writeRaw($base.'/no-reason.json', '{"version":1,"entries":[{"path":"app/Bad.php","kind":"md5","expected":1,"reason":""}]}');
            $staleAllowlist = self::writeAllowlist($base.'/stale.json', [
                ['path' => 'app/Bad.php', 'kind' => 'md5', 'expected' => 2, 'reason' => 'Selftest fixture: deliberately wrong expected count.'],
            ]);

            $cases = [
                ['positive control: sha256 + comment + method name pass', $base.'/good', $emptyAllowlist, 0],
                ['negative control: md5/sha1/hash(md5)/hmac(sha1) refuse', $base.'/bad', $emptyAllowlist, 1],
                ['reasoned allow-list permits the pinned exceptions', $base.'/bad', $fullAllowlist, 0],
                ['allow-list without a reason fails closed', $base.'/bad', $noReason, 2],
                ['missing allow-list fails closed', $base.'/bad', $base.'/does-not-exist.json', 2],
                ['stale allow-list count refuses', $base.'/bad', $staleAllowlist, 1],
            ];

            foreach ($cases as [$name, $root, $allowlist, $expected]) {
                $status = self::run($root, $allowlist, true);

                if ($status === $expected) {
                    fwrite(STDOUT, "PASS: {$name} (exit {$status})\n");

                    continue;
                }

                $failures++;
                fwrite(STDERR, sprintf("FAIL: %s (expected exit %d, got %d)\n", $name, $expected, $status));
            }

            fwrite(STDOUT, $failures === 0
                ? "RESULT: SELFTEST PASS (6/6 controls; refusal proven on negative cases)\n"
                : "RESULT: SELFTEST FAIL ({$failures}/6 controls)\n");
        } finally {
            self::removeTree($base);
        }

        return $failures === 0 ? 0 : 1;
    }

    /**
     * @param  array<string, string>  $files
     */
    private static function makeTree(string $root, array $files): void
    {
        foreach ($files as $relative => $contents) {
            $path = $root.'/'.$relative;
            if (! is_dir(dirname($path)) && ! mkdir(dirname($path), 0777, true) && ! is_dir(dirname($path))) {
                throw new RuntimeException('REFUSE: cannot create selftest directory: '.dirname($path));
            }
            if (file_put_contents($path, $contents) === false) {
                throw new RuntimeException("REFUSE: cannot write selftest fixture: {$path}");
            }
        }
    }

    /**
     * @param  list<array{path: string, kind: string, expected: int, reason: string}>  $entries
     */
    private static function writeAllowlist(string $path, array $entries): string
    {
        return self::writeRaw($path, json_encode(['version' => 1, 'entries' => $entries], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private static function writeRaw(string $path, string $contents): string
    {
        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException("REFUSE: cannot write selftest allow-list: {$path}");
        }

        return $path;
    }

    private static function removeTree(string $root): void
    {
        if (! is_dir($root)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($root);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (($argv[1] ?? null) === '--selftest' && count($argv) === 2) {
        exit(LegacyHashCallGate::selftest());
    }
    if (count($argv) !== 1) {
        fwrite(STDERR, "usage: php scripts/check_legacy_hash_calls.php [--selftest]\n");
        exit(2);
    }

    $root = dirname(__DIR__);
    exit(LegacyHashCallGate::run($root, $root.'/scripts/legacy_hash_allowlist.json'));
}
