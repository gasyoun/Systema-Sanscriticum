<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * H1644 — thin pedagogy_export → vendor sync (does not enable features.rq4_study).
 */
class SyncPedagogyExportFromSgTest extends TestCase
{
    public function test_sync_copies_bank_and_leaves_flag_off(): void
    {
        config(['features.rq4_study' => false]);

        $exportDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sg_pedagogy_export_'.uniqid();
        mkdir($exportDir);

        $bank = [
            'method' => 'fixture',
            'sets' => [
                'pre_test' => [
                    ['root' => 'yat', 'slp1' => 'yat', 'ryad' => 'A1', 'tip' => 'II', 'set' => 'veṭ'],
                ],
                'post_test' => [],
                'retention_test' => [],
            ],
        ];
        $bankPath = $exportDir.DIRECTORY_SEPARATOR.'rq4_item_bank.json';
        file_put_contents($bankPath, json_encode($bank, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $sha = hash_file('sha256', $bankPath);

        $manifest = [
            'schema_version' => '1.0.0',
            'generated_at' => '2026-07-25T00:00:00Z',
            'generator' => 'tests',
            'feeds' => [
                [
                    'id' => 'rq4_item_bank',
                    'path' => 'data/pedagogy_export/rq4_item_bank.json',
                    'sha256' => $sha,
                    'rights' => 'aggregate-public-safe',
                    'consumer_hint' => 'Systema resources/data/rq4_item_bank.json',
                ],
            ],
            'last_mile_hop_status' => [
                'A_reader' => 'shipped-in-Systema',
                'B_srs' => 'shipped-in-Systema',
                'C_difficulty' => 'shipped-in-Systema',
                'rq4_harness' => 'shipped-flag-off',
            ],
        ];
        file_put_contents(
            $exportDir.DIRECTORY_SEPARATOR.'export_manifest.json',
            json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );

        // A parallel Rq4StudyTest worker reads the checked-in item bank. A
        // write-and-restore fixture still exposes this one-item bank to it.
        $originalBase = base_path();
        $originalResource = resource_path();
        $originalStorage = storage_path();
        $originalBootstrap = $this->app->bootstrapPath();
        $originalLang = $this->app->langPath();
        $originalTarget = resource_path('data/rq4_item_bank.json');
        $originalHash = hash_file('sha256', $originalTarget);
        $isolatedBase = $exportDir.DIRECTORY_SEPARATOR.'isolated-app';
        $target = $isolatedBase.DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.'rq4_item_bank.json';

        try {
            $this->app->setBasePath($isolatedBase);
            $this->assertSame($isolatedBase, base_path());
            $this->assertSame($target, resource_path('data/rq4_item_bank.json'));
            $this->assertSame(resource_path(), $this->app->make('path.resources'));
            $this->assertSame(storage_path(), $this->app->make('path.storage'));
            $code = Artisan::call('pedagogy:sync-sg-export', [
                '--path' => $exportDir,
            ]);
            $this->assertSame(0, $code, Artisan::output());
            $this->assertFileExists($target);
            $this->assertSame($originalHash, hash_file('sha256', $originalTarget), 'Shared tracked bank must remain unchanged during the synthetic sync.');

            $loaded = json_decode((string) file_get_contents($target), true);
            $this->assertSame('yat', $loaded['sets']['pre_test'][0]['slp1']);
            $this->assertFalse(config('features.rq4_study'));
        } finally {
            $this->app->setBasePath($originalBase);
            $this->app->useBootstrapPath($originalBootstrap);
            $this->app->useLangPath($originalLang);
            @unlink($target);
            @rmdir(dirname($target));
            @rmdir(dirname($target, 2));
            @rmdir($isolatedBase);
            @unlink($exportDir.DIRECTORY_SEPARATOR.'export_manifest.json');
            @unlink($exportDir.DIRECTORY_SEPARATOR.'rq4_item_bank.json');
            @rmdir($exportDir);
        }

        $this->assertSame($originalBase, base_path());
        $this->assertSame($originalResource, resource_path());
        $this->assertSame($originalStorage, storage_path());
        $this->assertSame($originalBootstrap, $this->app->bootstrapPath());
        $this->assertSame($originalLang, $this->app->langPath());
        $this->assertSame($originalBase, $this->app->make('path.base'));
        $this->assertSame($originalResource, $this->app->make('path.resources'));
        $this->assertSame($originalStorage, $this->app->make('path.storage'));
        $this->assertSame($originalHash, hash_file('sha256', $originalTarget));
        $this->assertDirectoryDoesNotExist($exportDir);
    }

    public function test_schema_major_mismatch_fails(): void
    {
        $exportDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sg_pedagogy_export_bad_'.uniqid();
        mkdir($exportDir);
        file_put_contents(
            $exportDir.DIRECTORY_SEPARATOR.'export_manifest.json',
            json_encode(['schema_version' => '0.9.0', 'feeds' => []])
        );

        try {
            $code = Artisan::call('pedagogy:sync-sg-export', [
                '--path' => $exportDir,
                '--min-major' => 1,
            ]);
            $this->assertSame(1, $code);
        } finally {
            @unlink($exportDir.DIRECTORY_SEPARATOR.'export_manifest.json');
            @rmdir($exportDir);
        }
    }
}
