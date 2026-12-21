<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\TeacherGuide;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherGuideTableReflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_guide_renders_tables_with_wrapping_scoped_to_the_guide(): void
    {
        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $teacher = User::factory()->create(['role' => Roles::TEACHER]);

        $this->actingAs($teacher)->get(TeacherGuide::getUrl())
            ->assertOk()
            ->assertSee('<article class="teacher-guide', false)
            ->assertSee('<table>', false)
            ->assertSee('<th>', false)
            ->assertSee('.teacher-guide { overflow-wrap: anywhere; }', false);
    }
}
