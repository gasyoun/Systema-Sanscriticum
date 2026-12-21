<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\TeacherResource;
use App\Models\Course;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TeacherPublicPageSettingsCopyTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_editor_describes_the_scope_of_the_public_page_toggle(): void
    {
        Http::preventStrayRequests();

        $teacher = Teacher::factory()->create([
            'name' => 'Учебный Преподаватель Фонетики',
            'page_enabled' => false,
            'page_slug' => 'fixture-teacher-phonetics',
        ]);
        $other = Teacher::factory()->create([
            'name' => 'Учебный Преподаватель Синтаксиса',
            'page_enabled' => true,
            'page_slug' => 'fixture-teacher-syntax',
        ]);
        $course = Course::factory()->create([
            'title' => 'Синтетическая фонетика',
            'is_visible' => true,
            'teacher_id' => $teacher->id,
        ]);

        $this->get(route('teachers.index'))->assertOk()
            ->assertDontSeeText($teacher->name)
            ->assertSeeText($other->name);
        $this->get(route('shop.course.show', $course->slug))->assertOk()
            ->assertSeeText($teacher->name);

        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]))
            ->get(TeacherResource::getUrl('edit', ['record' => $teacher]))
            ->assertOk()
            ->assertSeeText('«Показывать на сайте» включает карточку в списке /prepodavately и отдельную страницу преподавателя.')
            ->assertSeeText('Этот переключатель не скрывает имя и фото преподавателя на страницах курсов.')
            ->assertDontSeeText('на сайте преподаватель нигде не виден');
    }
}
