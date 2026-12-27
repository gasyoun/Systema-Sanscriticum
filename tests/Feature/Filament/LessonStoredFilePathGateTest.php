<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\LessonResource\Pages\EditLesson;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class LessonStoredFilePathGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_cannot_point_a_lesson_at_another_course_file_or_escape_the_directory(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Storage::fake('local');
        Storage::disk('local')->put('transcripts/own.json', '{"text":"own-transcript"}');
        Storage::disk('local')->put('transcripts/foreign.json', '{"text":"foreign-secret"}');
        Storage::disk('local')->put('lesson-materials/own.pdf', 'own-pdf');
        Storage::disk('local')->put('lesson-materials/foreign.pdf', 'foreign-pdf');
        Storage::disk('local')->put('private-secret.txt', 'outside-secret');

        $teacher = Teacher::query()->create([
            'name' => 'Свой преподаватель',
            'email' => 'own-teacher-file-gate@example.test',
        ]);
        $otherTeacher = Teacher::query()->create([
            'name' => 'Чужой преподаватель',
            'email' => 'other-teacher-file-gate@example.test',
        ]);
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
        $own = Course::factory()->create([
            'title' => 'Свой курс',
            'slug' => 'svoy-kurs-file-gate',
            'teacher_id' => $teacher->id,
            'is_active' => true,
        ]);
        $foreign = Course::factory()->create([
            'title' => 'Чужой курс',
            'slug' => 'chuzhoy-kurs-file-gate',
            'teacher_id' => $otherTeacher->id,
            'is_active' => true,
        ]);
        $group = Group::query()->create([
            'name' => 'Группа своего курса',
            'slug' => 'gruppa-svoy-kurs-file-gate',
        ]);
        $own->groups()->attach($group->id);
        $student = User::factory()->create();
        $student->groups()->attach($group->id);

        $lesson = Lesson::factory()->create([
            'course_id' => $own->id,
            'title' => 'Свой урок',
            'is_published' => true,
            'is_free' => true,
            'transcript_file' => 'transcripts/own.json',
            'attachments' => ['lesson-materials/own.pdf'],
            'homework_enabled' => true,
            'homework_prompt' => 'Прочитайте текст.',
            'homework_attachments' => ['homework-prompts/own.txt'],
        ]);
        Storage::disk('local')->put('homework-prompts/own.txt', 'own-homework');
        Storage::disk('local')->put('homework-prompts/foreign.txt', 'foreign-homework');
        Lesson::factory()->create([
            'course_id' => $foreign->id,
            'title' => 'Чужой урок',
            'is_published' => true,
            'transcript_file' => 'transcripts/foreign.json',
            'attachments' => ['lesson-materials/foreign.pdf'],
        ]);

        $this->actingAs($teacherUser);

        Livewire::test(EditLesson::class, ['record' => $lesson->getRouteKey()])
            ->assertOk()
            ->set('data.transcript_file', ['forged-transcript' => 'transcripts/foreign.json'])
            ->set('data.attachments', ['forged-material' => 'lesson-materials/foreign.pdf'])
            ->set('data.homework_attachments', ['forged-homework' => 'homework-prompts/foreign.txt'])
            ->call('save')
            ->assertHasFormErrors(['transcript_file', 'attachments', 'homework_attachments']);

        $lesson->refresh();
        $this->assertSame('transcripts/own.json', $lesson->transcript_file);
        $this->assertSame(['lesson-materials/own.pdf'], $lesson->attachments);
        $this->assertSame(['homework-prompts/own.txt'], $lesson->homework_attachments);

        Livewire::test(EditLesson::class, ['record' => $lesson->getRouteKey()])
            ->set('data.transcript_file', ['forged-traversal' => 'transcripts/../private-secret.txt'])
            ->call('save')
            ->assertHasFormErrors(['transcript_file']);

        $this->assertSame('transcripts/own.json', $lesson->fresh()->transcript_file);

        $transcript = $this->actingAs($student)
            ->get('/c/'.$own->slug.'/u/'.$lesson->id.'/transcript');
        $transcript->assertOk();
        $this->assertStringContainsString('own-transcript', $transcript->streamedContent());
        $this->assertStringNotContainsString('foreign-secret', $transcript->streamedContent());

        $material = $this->actingAs($student)
            ->get('/c/'.$own->slug.'/u/'.$lesson->id.'/materials/own.pdf');
        $material->assertOk();
        $this->assertSame('own-pdf', $material->streamedContent());
    }

    public function test_teacher_can_keep_the_lesson_files_and_edit_the_title(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Storage::fake('local');
        Storage::disk('local')->put('transcripts/own.json', '{"text":"own-transcript"}');
        Storage::disk('local')->put('lesson-materials/own.pdf', 'own-pdf');

        $teacher = Teacher::query()->create([
            'name' => 'Свой преподаватель',
            'email' => 'own-teacher-file-keep@example.test',
        ]);
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
        $course = Course::factory()->create([
            'title' => 'Свой курс',
            'teacher_id' => $teacher->id,
            'is_active' => true,
        ]);
        $lesson = Lesson::factory()->create([
            'course_id' => $course->id,
            'title' => 'Свой урок',
            'is_published' => true,
            'transcript_file' => 'transcripts/own.json',
            'attachments' => ['lesson-materials/own.pdf'],
        ]);

        $this->actingAs($teacherUser);

        Livewire::test(EditLesson::class, ['record' => $lesson->getRouteKey()])
            ->assertOk()
            ->fillForm(['title' => 'Свой урок после правки'])
            ->call('save')
            ->assertHasNoFormErrors();

        $lesson->refresh();
        $this->assertSame('Свой урок после правки', $lesson->title);
        $this->assertSame('transcripts/own.json', $lesson->transcript_file);
        $this->assertSame(['lesson-materials/own.pdf'], $lesson->attachments);
    }

    public function test_staff_transcript_download_refuses_a_path_that_leaves_the_directory(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('private-secret.txt', 'outside-secret');

        $admin = User::factory()->create([
            'role' => Roles::ADMIN,
            'is_admin' => true,
        ]);
        $lesson = Lesson::factory()->for(Course::factory())->create([
            'transcript_file' => 'transcripts/../private-secret.txt',
        ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.lesson.transcript', $lesson));

        $response->assertNotFound();
        $response->assertDontSee('outside-secret', false);
    }
}
