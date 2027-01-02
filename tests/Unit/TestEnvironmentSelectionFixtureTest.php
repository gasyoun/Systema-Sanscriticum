<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;

class TestEnvironmentSelectionFixtureTest extends TestCase
{
    public function test_the_committed_baseline_wins_over_the_ordinary_env_file(): void
    {
        $this->assertEnvironmentSelection(false, '.env.example', 'example');
    }

    public function test_an_explicit_testing_override_does_not_read_the_ordinary_env_file(): void
    {
        $this->assertEnvironmentSelection(true, '.env.testing', 'testing');
    }

    private function assertEnvironmentSelection(bool $withOverride, string $expectedFile, string $expectedValue): void
    {
        $checkout = dirname(__DIR__, 2);
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'systema-env-fixture-'.bin2hex(random_bytes(12));
        $files = new Filesystem;
        $this->assertTrue($files->makeDirectory($directory, 0700));

        try {
            $this->assertTrue($files->makeDirectory($directory.'/bootstrap', 0700));
            $this->assertTrue($files->makeDirectory($directory.'/tests', 0700));
            $this->assertTrue($files->copy($checkout.'/tests/CreatesApplication.php', $directory.'/tests/CreatesApplication.php'));

            $files->put($directory.'/.env', "SYSTEMA_FIXTURE_ENV_VALUE=ambient\nSYSTEMA_FIXTURE_AMBIENT_ONLY=only-in-ambient\n");
            $files->put($directory.'/.env.example', "SYSTEMA_FIXTURE_ENV_VALUE=example\n");
            if ($withOverride) {
                $files->put($directory.'/.env.testing', "SYSTEMA_FIXTURE_ENV_VALUE=testing\n");
            }

            // Keep the actual test trait and Laravel env loader; the temporary
            // bootstrap wires no other bootstrappers, app services or databases.
            $files->put($directory.'/bootstrap/app.php', <<<'PHP'
                <?php

                use Illuminate\Contracts\Console\Kernel;
                use Illuminate\Foundation\Application;
                use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;

                $app = new Application(dirname(__DIR__));
                $app->instance(Kernel::class, new class($app)
                {
                    public function __construct(private readonly Application $app)
                    {
                    }

                    public function bootstrap(): void
                    {
                        (new LoadEnvironmentVariables)->bootstrap($this->app);
                    }
                });

                return $app;
                PHP);

            $autoload = var_export($checkout.'/vendor/autoload.php', true);
            $files->put($directory.'/probe.php', "<?php\n\nrequire {$autoload};\n".<<<'PHP'

                require __DIR__.'/tests/CreatesApplication.php';

                $fixture = new class
                {
                    use \Tests\CreatesApplication;
                };
                $app = $fixture->createApplication();

                echo json_encode([
                    'file' => $app->environmentFile(),
                    'value' => \Illuminate\Support\Env::get('SYSTEMA_FIXTURE_ENV_VALUE'),
                    'ambient_only' => \Illuminate\Support\Env::get('SYSTEMA_FIXTURE_AMBIENT_ONLY'),
                ], JSON_THROW_ON_ERROR);
                PHP);

            // Fresh CLI environment, not a subprocess inheriting local flags.
            $process = proc_open(
                [PHP_BINARY, $directory.'/probe.php'],
                [
                    0 => ['pipe', 'r'],
                    1 => ['file', $directory.'/result.json', 'w'],
                    2 => ['file', $directory.'/stderr.txt', 'w'],
                ],
                $pipes,
                $directory,
                ['APP_ENV' => 'testing'],
            );
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $exit = proc_close($process);
            $this->assertSame(0, $exit, $files->get($directory.'/stderr.txt'));

            $this->assertSame(
                ['file' => $expectedFile, 'value' => $expectedValue, 'ambient_only' => null],
                json_decode($files->get($directory.'/result.json'), true, flags: JSON_THROW_ON_ERROR),
            );
        } finally {
            $files->deleteDirectory($directory);
        }
    }
}
