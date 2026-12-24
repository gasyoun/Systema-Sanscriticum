<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\UnissuedCertificates;
use App\Models\User;
use App\Services\UnissuedCertificatesReport;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class UnissuedCertificatesEmptyFiltersTest extends TestCase
{
    use RefreshDatabase;

    public function test_empty_report_preserves_filterable_tuple_schema(): void
    {
        User::factory()->create();
        $report = app(UnissuedCertificatesReport::class);

        foreach ([
            [],
            ['d.document_type' => 'certificate'],
            ['d.course_id' => 1],
            ['d.document_type' => 'spravka', 'd.course_id' => 1],
        ] as $filter) {
            $query = $report->query(collect())->where($filter);
            $this->assertSame(0, $query->count());
            $this->assertCount(0, $query->orderBy('users.name')->get());
        }
    }

    public function test_manager_can_filter_an_empty_report(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));
        $report = new class extends UnissuedCertificatesReport
        {
            public function tuples(): Collection
            {
                return collect();
            }
        };
        $this->app->instance(UnissuedCertificatesReport::class, $report);

        $this->get(UnissuedCertificates::getUrl())
            ->assertOk()->assertSee('Невыданных документов нет');

        Livewire::test(UnissuedCertificates::class)
            ->filterTable('document_type', 'certificate')
            ->assertSuccessful()
            ->assertSee('По выбранным условиям ничего не найдено');
    }
}
