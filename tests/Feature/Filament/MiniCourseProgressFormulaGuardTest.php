<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\MiniCourseProgress;
use App\Models\Course;
use App\Models\Group;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MiniCourseProgressFormulaGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_neutralizes_a_formula_shaped_student_name(): void
    {
        config(['mini_courses.slug' => 'formula-mini-course']);
        config(['mini_courses.grammar_course_id' => 0]);
        config(['mini_courses.trial_course_id' => 0]);

        $course = Course::factory()->create(['slug' => 'formula-mini-course']);
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);

        $student = User::factory()->create([
            'name' => '=1+1',
            'email' => 'formula-mini@example.test',
        ]);
        $student->groups()->attach($group->id);
        $student->courses()->attach($course->id, [
            'status' => 'Записался',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $component = Livewire::actingAs($admin)
            ->test(MiniCourseProgress::class)
            ->callAction('export');

        $csv = base64_decode($component->effects['download']['content']);

        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringNotContainsString("\n=1+1;", $csv);
        $this->assertStringContainsString('formula-mini@example.test', $csv);
    }

    public function test_export_keeps_an_ordinary_student_name_unchanged(): void
    {
        config(['mini_courses.slug' => 'plain-mini-course']);
        config(['mini_courses.grammar_course_id' => 0]);
        config(['mini_courses.trial_course_id' => 0]);

        $course = Course::factory()->create(['slug' => 'plain-mini-course']);
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);

        $student = User::factory()->create([
            'name' => 'Экспортная Анна',
            'email' => 'anna-plain@example.test',
        ]);
        $student->groups()->attach($group->id);
        $student->courses()->attach($course->id, [
            'status' => 'Записался',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $component = Livewire::actingAs($admin)
            ->test(MiniCourseProgress::class)
            ->callAction('export');

        $csv = base64_decode($component->effects['download']['content']);

        $this->assertStringContainsString('Экспортная Анна', $csv);
        $this->assertStringNotContainsString("'Экспортная Анна", $csv);
    }
}
