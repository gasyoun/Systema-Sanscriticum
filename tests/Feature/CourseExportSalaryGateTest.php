<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CourseResource\Pages\ListCourses;
use App\Models\Course;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Actions\Exports\Models\Export;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class CourseExportSalaryGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_course_export_omits_salary_and_chat_link(): void
    {
        $csv = $this->exportAs(Roles::MANAGER);

        $this->assertStringContainsString('Курс ставки', $csv);
        $this->assertStringNotContainsString('77777', $csv);
        $this->assertStringNotContainsString('Ставка', $csv);
        $this->assertStringNotContainsString('Схема ЗП', $csv);
        $this->assertStringNotContainsString('secret-course-chat', $csv);
        $this->assertStringNotContainsString('Ссылка на чат', $csv);
    }

    public function test_teacher_course_export_omits_salary_and_keeps_own_chat_link(): void
    {
        $csv = $this->exportAs(Roles::TEACHER);

        $this->assertStringContainsString('Курс ставки', $csv);
        $this->assertStringContainsString('secret-course-chat', $csv);
        $this->assertStringNotContainsString('77777', $csv);
        $this->assertStringNotContainsString('Ставка', $csv);
    }

    public function test_admin_course_export_still_includes_salary_and_chat_link(): void
    {
        $csv = $this->exportAs(Roles::ADMIN);

        $this->assertStringContainsString('77777', $csv);
        $this->assertStringContainsString('secret-course-chat', $csv);
        $this->assertStringContainsString('Ставка', $csv);
    }

    private function exportAs(string $role): string
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Storage::fake('local');

        $teacher = Teacher::factory()->create();
        Course::factory()->create([
            'title' => 'Курс ставки',
            'teacher_id' => $teacher->id,
            'salary_type' => 'fix_total',
            'salary_value' => 77777,
            'chat_url' => 'https://t.me/secret-course-chat',
        ]);

        $actor = User::factory()->create([
            'role' => $role,
            'is_admin' => $role === Roles::ADMIN,
            'teacher_id' => $role === Roles::TEACHER ? $teacher->id : null,
        ]);

        Livewire::actingAs($actor)
            ->test(ListCourses::class)
            ->callAction('export')
            ->assertHasNoActionErrors();

        $export = Export::query()->latest('id')->first();
        $this->assertNotNull($export);

        $csv = '';
        foreach (Storage::disk($export->file_disk)->allFiles($export->getFileDirectory()) as $file) {
            if (str_ends_with($file, '.csv')) {
                $csv .= Storage::disk($export->file_disk)->get($file);
            }
        }

        $this->assertNotSame('', $csv);

        return $csv;
    }
}
