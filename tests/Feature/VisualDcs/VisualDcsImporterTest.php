<?php

declare(strict_types=1);

namespace Tests\Feature\VisualDcs;

use App\Models\VisualDcsRelease;
use App\Services\Learning\VisualDcsReleaseImporter;
use App\Support\ParallelSafePath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class VisualDcsImporterTest extends TestCase
{
    use RefreshDatabase;

    private ?string $fixtureRoot = null;

    protected function setUp(): void
    {
        parent::setUp();

        $storageRoot = 'visualdcs-importer-test-'.Str::uuid();
        $path = ParallelSafePath::storage('app/'.$storageRoot);
        $this->assertTrue(File::makeDirectory($path, 0700, true));
        $this->fixtureRoot = $path;

        config(['visualdcs.storage_root' => $storageRoot]);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->fixtureRoot !== null) {
                File::deleteDirectory($this->fixtureRoot);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function completePath(): string
    {
        return base_path('tests/fixtures/visualdcs/complete');
    }

    private function sparsePath(): string
    {
        return base_path('tests/fixtures/visualdcs/sparse');
    }

    public function test_import_promotes_complete_fixture(): void
    {
        $this->artisan('visualdcs:import', ['path' => $this->completePath()])
            ->assertSuccessful();

        $release = VisualDcsRelease::query()->promoted()->first();
        $this->assertNotNull($release);
        $this->assertSame('vdcs-fixture-complete-20260813', $release->release_id);
        $this->assertFileExists($release->storage_path.DIRECTORY_SEPARATOR.'verb-trainer.json');
    }

    public function test_reimport_same_release_is_noop(): void
    {
        $importer = app(VisualDcsReleaseImporter::class);
        $first = $importer->import($this->completePath());
        $second = $importer->import($this->completePath());

        $this->assertFalse($first['noop']);
        $this->assertTrue($second['noop']);
        $this->assertSame(1, VisualDcsRelease::query()->count());
    }

    public function test_corrupt_hash_is_rejected_and_keeps_previous(): void
    {
        app(VisualDcsReleaseImporter::class)->import($this->completePath());
        $before = VisualDcsRelease::query()->promoted()->first();

        $tmp = $this->fixtureRoot.DIRECTORY_SEPARATOR.'visualdcs-tmp-corrupt';
        $this->assertTrue(File::copyDirectory($this->sparsePath(), $tmp));
        $manifestPath = $tmp.DIRECTORY_SEPARATOR.'manifest.json';
        $manifest = json_decode(File::get($manifestPath), true, flags: JSON_THROW_ON_ERROR);
        $manifest['sha256']['verb-trainer.json'] = str_repeat('0', 64);
        $this->assertNotFalse(File::put($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR)));

        $this->artisan('visualdcs:import', ['path' => $tmp])
            ->expectsOutputToContain('SHA-256 mismatch for verb-trainer.json.')
            ->assertExitCode(1);
        $this->assertSame($before->id, VisualDcsRelease::query()->promoted()->value('id'));
    }

    public function test_wrong_version_is_rejected(): void
    {
        $tmp = $this->fixtureRoot.DIRECTORY_SEPARATOR.'visualdcs-tmp-version';
        $this->assertTrue(File::copyDirectory($this->completePath(), $tmp));
        $manifestPath = $tmp.DIRECTORY_SEPARATOR.'manifest.json';
        $manifest = json_decode(File::get($manifestPath), true, flags: JSON_THROW_ON_ERROR);
        $manifest['contractVersion'] = '2.0.0';
        $this->assertNotFalse(File::put($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR)));

        $this->artisan('visualdcs:import', ['path' => $tmp])
            ->expectsOutputToContain('Unsupported contractVersion 2.0.0')
            ->assertExitCode(1);
        $this->assertSame(0, VisualDcsRelease::query()->count());
    }

    public function test_rollback_restores_previous_release(): void
    {
        app(VisualDcsReleaseImporter::class)->import($this->completePath());
        app(VisualDcsReleaseImporter::class)->import($this->sparsePath());

        $this->assertSame(
            'vdcs-fixture-sparse-20260813',
            VisualDcsRelease::query()->promoted()->value('release_id')
        );

        $this->artisan('visualdcs:rollback')->assertSuccessful();

        $this->assertSame(
            'vdcs-fixture-complete-20260813',
            VisualDcsRelease::query()->promoted()->value('release_id')
        );
    }
}
