<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\DocumentationCatalog;
use App\Models\ProductDoc;
use App\Models\User;
use App\Support\ProductDocGitMeta;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;

class ProductDocGitMetaTest extends TestCase
{
    use RefreshDatabase;

    private function fakeTimeout(): void
    {
        Process::fake(['*' => static function () {
            throw new SymfonyTimeout(
                new SymfonyProcess(['git', 'log'], timeout: 5),
                SymfonyTimeout::TYPE_GENERAL,
            );
        }]);
    }

    public function test_optional_git_metadata_timeout_returns_null(): void
    {
        $this->fakeTimeout();
        $this->assertNull(ProductDocGitMeta::lastCommitDate('docs/synthetic-product-doc-timeout.md'));
    }

    public function test_super_admin_catalog_renders_when_git_metadata_times_out(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->fakeTimeout();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN, 'is_admin' => true]));
        ProductDoc::factory()->create([
            'title' => 'Синтетическое руководство',
            'source_path' => 'docs/synthetic-product-doc-timeout.md',
            'url_path' => '/admin',
            'is_active' => true,
        ]);
        $this->get(DocumentationCatalog::getUrl())
            ->assertOk()->assertSee('Синтетическое руководство')->assertSee('data-super-meta', false);
    }

    public function test_other_git_results_are_preserved(): void
    {
        Process::fake(['*' => Process::result(output: "2026-12-01\n")]);
        $this->assertSame('2026-12-01', ProductDocGitMeta::lastCommitDate('docs/synthetic.md'));

        Process::fake(['*' => Process::result(exitCode: 127)]);
        $this->assertNull(ProductDocGitMeta::lastCommitDate('docs/synthetic.md'));

        Process::fake(['*' => Process::result(output: '')]);
        $this->assertNull(ProductDocGitMeta::lastCommitDate('docs/synthetic.md'));
        $this->assertNull(ProductDocGitMeta::lastCommitDate('../synthetic.md'));
    }
}
