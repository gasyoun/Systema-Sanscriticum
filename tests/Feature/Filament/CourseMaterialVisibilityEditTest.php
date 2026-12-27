<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CourseMaterialResource;
use App\Filament\Resources\CourseMaterialResource\Pages\CreateCourseMaterial;
use App\Filament\Resources\CourseMaterialResource\Pages\EditCourseMaterial;
use App\Filament\Resources\CourseMaterialResource\Pages\ListCourseMaterials;
use App\Models\Course;
use App\Models\CourseMaterial;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

final class CourseMaterialVisibilityEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_can_edit_visibility_and_student_library_reflects_the_saved_state(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config(['features.course_library' => true, 'features.cabinet_hybrid' => false]);
        $teacher = Teacher::factory()->create();
        $reviewer = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]);
        $student = User::factory()->create();
        $course = Course::factory()->create(['teacher_id' => $teacher->id, 'is_active' => true]);
        $secondCourse = Course::factory()->create(['teacher_id' => $teacher->id, 'is_active' => true]);
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        $student->groups()->attach($group->id);
        $lesson = Lesson::factory()->for($course)->free()->create(['title' => 'Учебный урок 1']);
        $secondLesson = Lesson::factory()->for($secondCourse)->free()->create(['title' => 'Учебный урок 2']);
        $material = CourseMaterial::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'title' => 'Учебный материал для включения',
            'source_url' => 'https://example.invalid/fixture.pdf',
            'is_visible' => false,
            'note' => 'Синтетическое примечание',
        ]);
        $control = CourseMaterial::create([
            'course_id' => $course->id,
            'title' => 'Учебный материал уже виден',
            'source_url' => 'https://example.invalid/control.pdf',
            'is_visible' => true,
        ]);
        $url = route('student.course.library', $course->slug);
        $this->actingAs($student)->get($url)->assertOk()
            ->assertSee($control->title)->assertDontSee($material->title);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($reviewer);
        Livewire::test(ListCourseMaterials::class)->filterTable('course_id', $course->id)
            ->filterTable('is_visible', false)->assertCanSeeTableRecords([$material])->assertCanNotSeeTableRecords([$control]);

        $this->get(CourseMaterialResource::getUrl('edit', ['record' => $material]))->assertOk()
            ->assertSee('Показывать студентам');
        $edit = Livewire::test(EditCourseMaterial::class, ['record' => $material->id])
            ->assertFormSet(['course_id' => $course->id, 'lesson_id' => $lesson->id, 'is_visible' => false]);
        $options = $edit->instance()->form->getFlatFields()['lesson_id']->getOptions();
        $this->assertSame([$lesson->id => $lesson->title], $options);

        $edit->fillForm(['is_visible' => true])->call('save')->assertHasNoFormErrors();
        $this->assertTrue($material->refresh()->is_visible);
        $this->assertSame($lesson->id, $material->lesson_id);
        Livewire::test(ListCourseMaterials::class)->filterTable('course_id', $course->id)
            ->filterTable('is_visible', true)->assertCanSeeTableRecords([$material, $control]);
        $this->actingAs($student)->get($url)->assertOk()
            ->assertSee($material->title)->assertSee($control->title)->assertSee($material->effectiveUrl(), false);

        $this->actingAs($reviewer);
        Livewire::test(EditCourseMaterial::class, ['record' => $material->id])
            ->fillForm(['is_visible' => false])->call('save')->assertHasNoFormErrors();
        $this->assertFalse($material->refresh()->is_visible);
        $this->assertSame('Синтетическое примечание', $material->note);
        $this->assertSame('https://example.invalid/fixture.pdf', $material->source_url);
        Livewire::test(ListCourseMaterials::class)->filterTable('course_id', $course->id)
            ->filterTable('is_visible', true)->assertCanSeeTableRecords([$control])->assertCanNotSeeTableRecords([$material]);
        $this->actingAs($student)->get($url)->assertOk()
            ->assertSee($control->title)->assertDontSee($material->title);

        // The shared create form still repopulates the dependent lesson selector
        // when the teacher chooses another course they teach.
        $this->actingAs($reviewer);
        $create = Livewire::test(CreateCourseMaterial::class)->assertSuccessful()
            ->fillForm(['course_id' => $course->id, 'lesson_id' => $lesson->id])
            ->fillForm(['course_id' => $secondCourse->id])
            ->assertFormSet(['lesson_id' => null]);
        $this->assertSame([$secondLesson->id => $secondLesson->title], $create->instance()->form->getFlatFields()['lesson_id']->getOptions());

        $this->assertDatabaseCount('course_materials', 2);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
