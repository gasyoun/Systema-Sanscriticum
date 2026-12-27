<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class LessonDownloadPathScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_material_and_homework_downloads_refuse_transcript_and_student_homework_paths(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        [$student, $course, $lesson] = $this->enrolledLesson([
            'is_free' => true,
            'attachments' => [
                'lesson-materials/ordinary.pdf',
                'legacy/own.pdf',
                'transcripts/foreign.json',
                'homework/9/1/secret-work.txt',
            ],
            'homework_attachments' => [
                'homework-prompts/ref.pdf',
                'homework/9/1/secret-work.txt',
            ],
            'transcript_file' => 'homework/9/1/secret-work.txt',
        ]);

        Storage::disk('local')->put('lesson-materials/ordinary.pdf', 'ORDINARY');
        Storage::disk('local')->put('legacy/own.pdf', 'LEGACY');
        Storage::disk('local')->put('transcripts/foreign.json', 'FOREIGN-TRANSCRIPT');
        Storage::disk('local')->put('homework/9/1/secret-work.txt', 'STUDENT-HOMEWORK');
        Storage::disk('local')->put('homework-prompts/ref.pdf', 'HOMEWORK-REF');

        $this->actingAs($student);

        $this->get('/c/'.$course->slug.'/u/'.$lesson->id.'/materials/ordinary.pdf')
            ->assertOk()
            ->assertStreamedContent('ORDINARY');
        $this->get('/c/'.$course->slug.'/u/'.$lesson->id.'/materials/own.pdf')
            ->assertOk()
            ->assertStreamedContent('LEGACY');
        $this->get('/c/'.$course->slug.'/u/'.$lesson->id.'/homework-files/ref.pdf')
            ->assertOk()
            ->assertStreamedContent('HOMEWORK-REF');

        $this->get('/c/'.$course->slug.'/u/'.$lesson->id.'/materials/foreign.json')->assertNotFound();
        $this->get('/c/'.$course->slug.'/u/'.$lesson->id.'/materials/secret-work.txt')->assertNotFound();
        $this->get('/c/'.$course->slug.'/u/'.$lesson->id.'/homework-files/secret-work.txt')->assertNotFound();
        $this->get('/c/'.$course->slug.'/u/'.$lesson->id.'/transcript')->assertNotFound();

        $lesson->forceFill([
            'attachments' => [
                './homework/9/1/secret-work.txt',
                './transcripts/foreign.json',
                '/homework/9/1/secret-work.txt',
                'homework\\9\\1\\secret-work.txt',
            ],
        ])->save();
        $this->get('/c/'.$course->slug.'/u/'.$lesson->id.'/materials/secret-work.txt')->assertNotFound();
        $this->get('/c/'.$course->slug.'/u/'.$lesson->id.'/materials/foreign.json')->assertNotFound();
    }

    public function test_hindi_handout_refuses_transcript_and_student_homework_paths(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $hindi = Category::factory()->create(['name' => 'Хинди', 'slug' => 'hindi']);
        $course = Course::factory()->create([
            'title' => 'Хинди download scope',
            'slug' => 'hindi-download-scope',
            'is_active' => true,
        ]);
        $course->categories()->attach($hindi->id);
        $group = Group::create(['name' => 'Hindi download scope']);
        $course->groups()->attach($group->id);

        $lesson = Lesson::factory()->for($course)->create([
            'title' => 'Handout scope',
            'sort_order' => 1,
            'block_number' => 1,
            'is_published' => true,
            'is_free' => false,
            'attachments' => [
                'lesson_materials/handout.txt',
                'transcripts/foreign.json',
                'homework/9/1/secret-work.txt',
            ],
        ]);

        Storage::disk('local')->put('lesson_materials/handout.txt', 'HANDOUT');
        Storage::disk('local')->put('transcripts/foreign.json', 'FOREIGN-TRANSCRIPT');
        Storage::disk('local')->put('homework/9/1/secret-work.txt', 'STUDENT-HOMEWORK');

        $student = User::factory()->create();
        $student->groups()->attach($group->id);
        Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'tariff' => 'full',
            'status' => 'paid',
        ]));

        $this->actingAs($student);

        $this->get(route('student.lesson.handout', [$course->slug, $lesson->id, 'handout.txt']))
            ->assertOk()
            ->assertStreamedContent('HANDOUT');
        $this->get(route('student.lesson.handout', [$course->slug, $lesson->id, 'foreign.json']))
            ->assertNotFound();
        $this->get(route('student.lesson.handout', [$course->slug, $lesson->id, 'secret-work.txt']))
            ->assertNotFound();
    }

    /**
     * @param  array<string, mixed>  $lessonAttributes
     * @return array{0: User, 1: Course, 2: Lesson}
     */
    private function enrolledLesson(array $lessonAttributes): array
    {
        $course = Course::factory()->create(['is_active' => true]);
        $group = Group::create(['name' => 'Download scope']);
        $course->groups()->attach($group->id);
        $lesson = Lesson::factory()->for($course)->create($lessonAttributes + [
            'is_published' => true,
            'group_id' => $group->id,
        ]);
        $student = User::factory()->create();
        $student->groups()->attach($group->id);

        return [$student, $course, $lesson];
    }
}
