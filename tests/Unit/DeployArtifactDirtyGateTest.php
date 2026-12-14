<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * 14-12-2026: deploy.sh умирал сразу после сброса сгенерированного
 * Tiptap-ассета, до git pull. Причина — `grep -v` возвращает 1, когда
 * отфильтровал единственную строку; `set -euo pipefail` превращал это в
 * exit 1 без единого сообщения, а обёртка писала [blocked-preflight] при
 * здоровом сайте. Два fuse за день, код доезжал только ручным запуском.
 *
 * Тест проверяет и исходник (guard на месте), и поведение команд в bash.
 */
final class DeployArtifactDirtyGateTest extends TestCase
{
    private const ASSET = 'public/js/awcodes/tiptap-editor/components/tiptap.js';

    public function test_asset_filter_tolerates_empty_result_under_pipefail(): void
    {
        $script = file_get_contents(dirname(__DIR__, 2).'/deploy.sh');
        $this->assertNotFalse($script);

        $this->assertStringContainsString(
            'grep -vxF "$ASSET_JS" || true)',
            $script,
            'grep -v exit 1 on an empty result must be guarded in deploy.sh',
        );

        $shell = sprintf(
            'set -euo pipefail; DIRTY_FILES=%s; '
            .'DIRTY_FILES=$(printf \'%%s\\n\' "$DIRTY_FILES" | grep -vxF %s || true); '
            .'printf "[%%s]\\n" "$DIRTY_FILES"; echo REACHED_END',
            escapeshellarg(self::ASSET),
            escapeshellarg(self::ASSET),
        );

        // Windows PHP's escapeshellarg() removes embedded double quotes, so
        // nesting the shell snippet through exec() would rewrite the command.
        // Pass argv directly instead; bash receives the snippet verbatim.
        $process = new Process(['bash', '-c', $shell]);
        $process->run();

        $output = preg_split('/\R/', trim($process->getOutput().$process->getErrorOutput())) ?: [];

        $this->assertSame(0, $process->getExitCode(), 'bash must survive filtering the only dirty line: '.implode("\n", $output));
        $this->assertContains('[]', $output);
        $this->assertContains('REACHED_END', $output);
    }
}
