<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\UnissuedCertificates;
use App\Models\CertificateMilestone;
use App\Models\Course;
use App\Models\User;
use App\Services\UnissuedCertificatesReport;
use App\Support\Roles;
use Filament\Actions\Exports\Models\Export;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use League\Csv\Reader;
use Livewire\Livewire;
use Tests\TestCase;

class UnissuedCertificateExportRowsTest extends TestCase
{
    use RefreshDatabase;

    public function test_download_keeps_each_filtered_document_when_a_student_spans_two_csv_chunks(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('local');
        config(['queue.default' => 'sync', 'filament.default_filesystem_disk' => 'local']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $manager = User::factory()->create(['role' => Roles::MANAGER]);
        $this->actingAs($manager);
        $course = Course::factory()->create();
        $report = new class extends UnissuedCertificatesReport
        {
            public Collection $rows;

            public function tuples(): Collection
            {
                return $this->rows;
            }
        };
        $report->rows = collect();
        $expected = [];
        // The 100th student's two outstanding documents straddle the default 100-row boundary.
        foreach (range(1, 101) as $i) {
            $name = sprintf('Student %03d', $i);
            $count = $i === 100 ? 2 : 1;
            $student = User::factory()->create(['name' => $name]);
            $base = [
                'user_id' => $student->id, 'course_id' => $course->id,
                'group_id' => null, 'group_name' => null, 'trigger_date' => '2025-02-01',
            ];
            foreach (range(1, $count) as $occurrence) {
                $report->rows->push($base + [
                    'milestone_id' => 42, 'milestone_title' => 'Письмо',
                    'document_type' => CertificateMilestone::DOC_CERTIFICATE, 'occurrence' => $occurrence,
                ]);
                $expected[] = [$name, 'Письмо', (string) $occurrence];
            }
            if ($i === 100) {
                $report->rows->push($base + [
                    'milestone_id' => 43, 'milestone_title' => 'Другой документ',
                    'document_type' => CertificateMilestone::DOC_SPRAVKA, 'occurrence' => 1,
                ]);
            }
        }
        $this->app->instance(UnissuedCertificatesReport::class, $report);

        Livewire::test(UnissuedCertificates::class)
            ->filterTable('document_type', CertificateMilestone::DOC_CERTIFICATE)
            ->mountTableAction('export')
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();
        $export = Export::query()->sole();
        $this->assertSame(102, (int) $export->total_rows);
        $download = $this->actingAs($manager)
            ->get(route('filament.exports.download', ['export' => $export, 'format' => 'csv']))
            ->assertOk();
        $csv = Reader::createFromString($download->streamedContent());
        $csv->setHeaderOffset(0);
        $actual = [];
        foreach ($csv->getRecords() as $row) {
            $actual[] = [$row['Имя'], $row['Веха'], $row['Итерация']];
        }
        $this->assertCount(count($expected), $actual);
        $this->assertEqualsCanonicalizing($expected, $actual);
        $this->assertSame(array_column($expected, 0), array_column($actual, 0));
        $this->assertCount(2, collect($export->getFileDisk()->files($export->getFileDirectory()))
            ->filter(fn (string $file): bool => (bool) preg_match('/[0-9]{16}\.csv$/', $file)));
        $this->assertEquals($export->total_rows, $export->successful_rows);
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }
}
