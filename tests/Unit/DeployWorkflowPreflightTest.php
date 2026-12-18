<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

final class DeployWorkflowPreflightTest extends TestCase
{
    public function test_manual_deploy_preflight_fails_for_every_missing_value(): void
    {
        $bash = (new ExecutableFinder)->find('bash');
        if ($bash === null) {
            $this->markTestSkipped('The deploy preflight fixture requires Bash.');
        }

        $workflow = Yaml::parseFile(dirname(__DIR__, 2).'/.github/workflows/deploy.yml');
        $this->assertSame(['workflow_dispatch'], array_keys($workflow['on']));

        $job = $workflow['jobs']['deploy'];
        $this->assertFalse($job['continue-on-error'] ?? false);
        $steps = array_column($job['steps'], null, 'name');
        $guard = 'Check deploy secrets present';

        $this->assertArrayHasKey($guard, $steps);
        $this->assertArrayHasKey('Configure SSH', $steps);
        $this->assertArrayHasKey('Run deploy.sh over SSH', $steps);
        $order = array_flip(array_keys($steps));
        $this->assertLessThan($order['Configure SSH'], $order[$guard]);
        $this->assertLessThan($order['Run deploy.sh over SSH'], $order[$guard]);

        $step = $steps[$guard];
        $this->assertFalse($step['continue-on-error'] ?? false);
        $this->assertArrayNotHasKey('if', $step);
        $this->assertIsString($step['run']);

        // Symbolic values only: this never queries GitHub secrets, invokes a
        // workflow, or executes the SSH steps.
        $fields = [
            'DEPLOY_HOST' => 'fixture.invalid',
            'DEPLOY_USER' => 'fixture-user',
            'DEPLOY_SSH_KEY' => 'fixture-value',
        ];

        foreach ([null, ...array_keys($fields)] as $missing) {
            $placeholders = [];
            foreach ($fields as $field => $value) {
                $placeholders['${{ secrets.'.$field.' }}'] = $field === $missing ? '' : $value;
            }

            $shell = strtr($step['run'], $placeholders);
            $this->assertStringNotContainsString('${{', $shell, 'No live Actions expressions may reach Bash.');

            // The preflight is shell builtins only. This PATH is a file, so
            // external programs cannot be resolved.
            $process = new Process([
                $bash, '--noprofile', '--norc', '-e', '-o', 'pipefail', '-c', $shell,
            ], sys_get_temp_dir(), [
                'BASH_ENV' => false,
                'PATH' => __FILE__,
            ], timeout: 10);
            $process->run();

            $output = $process->getOutput().$process->getErrorOutput();
            $this->assertSame($missing === null ? 0 : 1, $process->getExitCode(), $output);
            if ($missing === null) {
                $this->assertStringContainsString('All deploy secrets present', $output);
            } else {
                $this->assertStringContainsString('::error::'.$missing.' secret missing', $output);
                $this->assertStringNotContainsString('All deploy secrets present', $output);
            }
        }
    }
}
