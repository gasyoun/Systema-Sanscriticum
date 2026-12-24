<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\UnissuedCertificates;
use App\Models\CertificateMilestone;
use App\Models\Course;
use App\Models\User;
use App\Services\UnissuedCertificatesReport;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\View\ComponentAttributeBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class UnissuedCertificatesEmptyStateTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('reportModes')]
    public function test_empty_state_distinguishes_the_report_from_its_filtered_rows(
        bool $hasDueRow,
        string $search,
        ?string $documentType,
        int $expectedRows,
        ?string $expectedHeading,
    ): void {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));
        $report = new class extends UnissuedCertificatesReport
        {
            public Collection $rows;

            public function tuples(): Collection
            {
                return $this->rows;
            }
        };
        $report->rows = collect();
        if ($hasDueRow) {
            $student = User::factory()->create(['name' => 'Ученик фикстуры']);
            $course = Course::factory()->create(['title' => 'Курс фикстуры']);
            $report->rows->push([
                'user_id' => $student->id,
                'milestone_id' => 41,
                'occurrence' => 1,
                'course_id' => $course->id,
                'document_type' => CertificateMilestone::DOC_CERTIFICATE,
                'milestone_title' => 'Синтетическая веха',
                'group_id' => null,
                'group_name' => null,
                'trigger_date' => '2026-01-03',
            ]);
        }
        $this->app->instance(UnissuedCertificatesReport::class, $report);

        $page = new UnissuedCertificates;
        $page->mountInteractsWithTable();
        $page->tableSearch = $search;
        $page->tableFilters = $documentType === null ? null : ['document_type' => ['value' => $documentType]];
        $page->bootedInteractsWithTable();

        $this->assertCount($expectedRows, $page->getTableRecords());
        if ($expectedHeading === null) {
            return;
        }

        $table = $page->getTable();
        $html = view('filament-tables::components.empty-state.index', [
            'actions' => [],
            'attributes' => new ComponentAttributeBag,
            'description' => $table->getEmptyStateDescription(),
            'heading' => $table->getEmptyStateHeading(),
            'icon' => $table->getEmptyStateIcon(),
        ])->render();
        $emptyState = new Crawler($html);
        $this->assertSame($expectedHeading, $emptyState->filter('.fi-ta-empty-state-heading')->text());
        $this->assertSame(
            $search !== '' || $documentType !== null
                ? 'Измените поисковый запрос или сбросьте фильтры.'
                : 'Либо все созревшие вехи закрыты документами, либо активных автовыдаваемых вех ещё нет.',
            $emptyState->filter('.fi-ta-empty-state-description')->text(),
        );
    }

    /** @return array<string, array{bool, string, ?string, int, ?string}> */
    public static function reportModes(): array
    {
        return [
            'report is empty' => [false, '', null, 0, 'Невыданных документов нет'],
            'one due document' => [true, '', null, 1, null],
            'another type selected' => [
                true, '', CertificateMilestone::DOC_SPRAVKA, 0, 'По выбранным условиям ничего не найдено',
            ],
            'search not matched' => [true, 'Поиск без совпадений', null, 0, 'По выбранным условиям ничего не найдено'],
        ];
    }
}
