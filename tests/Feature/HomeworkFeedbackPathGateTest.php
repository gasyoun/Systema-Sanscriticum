<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\HomeworkSubmissionResource\Pages\ViewHomeworkSubmission;
use App\Models\Course;
use App\Models\HomeworkComment;
use App\Models\HomeworkFile;
use App\Models\HomeworkSubmission;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class HomeworkFeedbackPathGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        Storage::fake('local');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_review_cannot_attach_another_students_file_or_a_path_outside_feedback(): void
    {
        [$teacherUser, $lesson, $course] = $this->courseWithTeacher();
        $studentA = User::factory()->create();
        $studentB = User::factory()->create();
        $submissionA = $this->submission($studentA, $lesson, $course);
        $submissionB = $this->submission($studentB, $lesson, $course);

        $foreignPath = 'homework/'.$studentB->id.'/'.$lesson->id.'/secret-work.txt';
        Storage::disk('local')->put($foreignPath, 'student-b-secret-homework');
        $commentB = $submissionB->comments()->create([
            'author_id' => $studentB->id,
            'author_role' => HomeworkComment::ROLE_STUDENT,
            'type' => HomeworkComment::TYPE_SUBMISSION,
            'body' => 'Моя работа',
        ]);
        HomeworkFile::query()->create([
            'comment_id' => $commentB->id,
            'disk' => 'local',
            'path' => $foreignPath,
            'original_name' => 'secret-work.txt',
            'size' => 24,
            'mime' => 'text/plain',
        ]);
        Storage::disk('local')->put('transcripts/paid.json', '{"text":"paid-transcript-secret"}');
        Storage::disk('local')->put('private-secret.txt', 'outside-secret');

        $ownFeedback = 'homework/feedback/'.$submissionA->id.'/pravki.txt';
        Storage::disk('local')->put($ownFeedback, 'правки по работе');

        $this->actingAs($teacherUser);

        Livewire::test(ViewHomeworkSubmission::class, ['record' => $submissionA->id])
            ->mountAction('accept')
            ->setActionData([
                'body' => 'Смотри файл',
                'feedback_files' => [
                    $foreignPath,
                    'transcripts/paid.json',
                    'homework/feedback/'.$submissionA->id.'/../../private-secret.txt',
                    $ownFeedback,
                ],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $review = HomeworkComment::query()
            ->where('submission_id', $submissionA->id)
            ->where('type', HomeworkComment::TYPE_REVIEW)
            ->firstOrFail();

        $this->assertSame([$ownFeedback], $review->files()->pluck('path')->all());
        $this->assertDatabaseMissing('homework_files', [
            'comment_id' => $review->id,
            'path' => $foreignPath,
        ]);

        $ownFile = $review->files()->where('path', $ownFeedback)->firstOrFail();
        $download = $this->actingAs($studentA)->get(route('homework.file.download', $ownFile));
        $download->assertOk();
        $this->assertSame('правки по работе', $download->streamedContent());

        $poisoned = HomeworkFile::query()->create([
            'comment_id' => $review->id,
            'disk' => 'local',
            'path' => $foreignPath,
            'original_name' => 'secret-work.txt',
            'size' => 24,
            'mime' => 'text/plain',
        ]);
        $this->actingAs($studentA)
            ->get(route('homework.file.download', $poisoned))
            ->assertNotFound();

        $traversal = HomeworkFile::query()->create([
            'comment_id' => $review->id,
            'disk' => 'local',
            'path' => 'homework/feedback/'.$submissionA->id.'/../../private-secret.txt',
            'original_name' => 'private-secret.txt',
            'size' => 14,
            'mime' => 'text/plain',
        ]);
        $this->actingAs($studentA)
            ->get(route('homework.file.download', $traversal))
            ->assertNotFound();
    }

    public function test_student_can_still_download_their_own_submitted_file(): void
    {
        [, $lesson, $course] = $this->courseWithTeacher();
        $student = User::factory()->create();
        $submission = $this->submission($student, $lesson, $course);
        $path = 'homework/'.$student->id.'/'.$lesson->id.'/work.txt';
        Storage::disk('local')->put($path, 'own-homework');
        $comment = $submission->comments()->create([
            'author_id' => $student->id,
            'author_role' => HomeworkComment::ROLE_STUDENT,
            'type' => HomeworkComment::TYPE_SUBMISSION,
            'body' => 'Сдача',
        ]);
        $file = HomeworkFile::query()->create([
            'comment_id' => $comment->id,
            'disk' => 'local',
            'path' => $path,
            'original_name' => 'work.txt',
            'size' => 12,
            'mime' => 'text/plain',
        ]);

        $download = $this->actingAs($student)->get(route('homework.file.download', $file));
        $download->assertOk();
        $this->assertSame('own-homework', $download->streamedContent());
    }

    /** @return array{0: User, 1: Lesson, 2: Course} */
    private function courseWithTeacher(): array
    {
        $teacher = Teacher::query()->create([
            'name' => 'Преподаватель проверки',
            'email' => 'teacher-feedback-gate@example.test',
        ]);
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
        $course = Course::factory()->create([
            'teacher_id' => $teacher->id,
            'is_active' => true,
        ]);
        $lesson = Lesson::factory()->for($course)->create([
            'is_published' => true,
        ]);

        return [$teacherUser, $lesson, $course];
    }

    private function submission(User $student, Lesson $lesson, Course $course): HomeworkSubmission
    {
        return HomeworkSubmission::query()->create([
            'user_id' => $student->id,
            'lesson_id' => $lesson->id,
            'course_id' => $course->id,
            'status' => HomeworkSubmission::STATUS_SUBMITTED,
            'last_activity_at' => now(),
        ]);
    }
}
