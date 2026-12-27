<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Widgets\TeacherLoadByDirectionChart;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TeacherLoadChartScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_chart_omits_another_teachers_name(): void
    {
        [$own, $foreign] = $this->teachers();
        $teacher = User::factory()->create([
            'role' => Roles::TEACHER,
            'is_admin' => false,
            'teacher_id' => $own->id,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $html = Livewire::actingAs($teacher)
            ->test(TeacherLoadByDirectionChart::class)
            ->assertOk()
            ->html();

        $this->assertStringContainsString($own->name, $html);
        $this->assertStringNotContainsString($foreign->name, $html);
    }

    public function test_admin_chart_keeps_every_teacher_name(): void
    {
        [$own, $foreign] = $this->teachers();
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $html = Livewire::actingAs($admin)
            ->test(TeacherLoadByDirectionChart::class)
            ->assertOk()
            ->html();

        $this->assertStringContainsString($own->name, $html);
        $this->assertStringContainsString($foreign->name, $html);
    }

    public function test_teacher_without_a_teacher_row_sees_no_chart_names(): void
    {
        [$own, $foreign] = $this->teachers();
        $teacher = User::factory()->create([
            'role' => Roles::TEACHER,
            'is_admin' => false,
            'teacher_id' => null,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $html = Livewire::actingAs($teacher)
            ->test(TeacherLoadByDirectionChart::class)
            ->assertOk()
            ->html();

        $this->assertStringNotContainsString($own->name, $html);
        $this->assertStringNotContainsString($foreign->name, $html);
    }

    /** @return array{Teacher, Teacher} */
    private function teachers(): array
    {
        return [
            Teacher::create(['name' => 'Свой учитель графика', 'email' => 'own-chart@example.test']),
            Teacher::create(['name' => 'Чужой учитель графика', 'email' => 'foreign-chart@example.test']),
        ];
    }
}
