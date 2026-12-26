<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class DeployFrontendBuildDecisionTest extends TestCase
{
    public function test_the_build_decision_handles_blade_docs_and_missing_manifest(): void
    {
        $finder = new ExecutableFinder;
        $bash = $finder->find('bash');
        $git = $finder->find('git');
        $grep = $finder->find('grep');

        if ($bash === null || $git === null || $grep === null) {
            $this->markTestSkipped('The frontend decision fixture requires Bash, Git, and grep.');
        }

        $script = file_get_contents(dirname(__DIR__, 2).'/deploy.sh');
        $this->assertIsString($script);
        // Execute the tracked decision function, not the deploy script around it.
        $this->assertSame(1, preg_match_all('/^need_npm_build\(\) \{\n.*?^\}$/ms', str_replace("\r\n", "\n", $script), $parts));
        $shell = <<<'BASH'
            set -euo pipefail
            git() {
              if [[ "$1" != diff ]]; then
                printf 'Unexpected Git operation in the decision fixture\n' >&2
                return 97
              fi
              "$FIXTURE_GIT" "$@"
            }
            grep() { "$FIXTURE_GREP" "$@"; }
            BASH;
        $shell .= "\n".$parts[0][0]."\n".'if need_npm_build; then echo fixture:build; else echo fixture:skip; fi';

        $files = new Filesystem;
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'systema-vite-decision-'.bin2hex(random_bytes(8));
        $env = [
            'GIT_DIR' => false,
            'GIT_INDEX_FILE' => false,
            'GIT_WORK_TREE' => false,
            'GIT_COMMON_DIR' => false,
            'GIT_CONFIG_COUNT' => false,
            'GIT_CONFIG_PARAMETERS' => false,
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => $root.'/empty-git-config',
        ];

        try {
            $files->ensureDirectoryExists($root.'/resources/views');
            $files->ensureDirectoryExists($root.'/docs');
            $files->ensureDirectoryExists($root.'/public/build');
            $files->ensureDirectoryExists($root.'/empty-path');
            $files->put($root.'/empty-git-config', '');
            $files->put($root.'/resources/views/example.blade.php', '<p>Before</p>'."\n");
            $files->put($root.'/docs/example.md', 'Before'."\n");
            $files->put($root.'/public/build/manifest.json', '{}');

            $runGit = static function (string ...$args) use ($git, $root, $env): string {
                $process = new Process([$git, '-c', 'user.name=Deploy fixture', '-c', 'user.email=fixture@example.invalid', ...$args], $root, $env, timeout: 10);

                return trim($process->mustRun()->getOutput());
            };
            $runGit('init', '--quiet', '--template=');
            $runGit('add', '--', 'resources/views/example.blade.php', 'docs/example.md');
            $runGit('commit', '--quiet', '--no-gpg-sign', '-m', 'Base');
            $base = $runGit('rev-parse', 'HEAD');

            $files->put($root.'/resources/views/example.blade.php', '<p>After</p>'."\n");
            $runGit('commit', '--quiet', '--no-gpg-sign', '-am', 'Change only a Blade view');
            $blade = $runGit('rev-parse', 'HEAD');

            $files->put($root.'/docs/example.md', 'After'."\n");
            $runGit('commit', '--quiet', '--no-gpg-sign', '-am', 'Change only documentation');
            $docs = $runGit('rev-parse', 'HEAD');

            foreach ([
                'Blade changes the build input' => [$base, $blade, 'fixture:build', true],
                'Docs do not change the build input' => [$blade, $docs, 'fixture:skip', true],
                'Missing manifest requires a build even at the same HEAD' => [$docs, $docs, 'fixture:build', false],
            ] as $case => [$old, $new, $expected, $hasManifest]) {
                if (! $hasManifest) {
                    $this->assertTrue($files->delete($root.'/public/build/manifest.json'));
                }

                // Only the two fixture commands are exposed, with no deploy or npm on PATH.
                $process = new Process([$bash, '--noprofile', '--norc', '-c', $shell], $root, $env + [
                    'BASH_ENV' => false,
                    'PATH' => $root.'/empty-path',
                    'FIXTURE_GIT' => str_replace('\\', '/', $git),
                    'FIXTURE_GREP' => str_replace('\\', '/', $grep),
                    'FORCE_NPM' => '0',
                    'OLD_FULL' => $old,
                    'NEW_FULL' => $new,
                    'OLD_COMMIT' => substr($old, 0, 7),
                    'NEW_COMMIT' => substr($new, 0, 7),
                ], timeout: 10);
                $process->mustRun();

                $output = preg_split('/\R/', trim($process->getOutput())) ?: [];
                $this->assertSame('', $process->getErrorOutput(), $case);
                $this->assertSame($expected, end($output), $case.': '.$process->getOutput());
            }
        } finally {
            $files->deleteDirectory($root);
        }
    }
}
