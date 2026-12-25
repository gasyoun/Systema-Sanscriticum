<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\HomeworkSubmissionResource\Pages\ViewHomeworkSubmission;
use App\Models\Course;
use App\Models\HomeworkComment;
use App\Models\HomeworkSubmission;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

final class HomeworkReviewAttachmentHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_same_named_feedback_remains_downloadable_from_every_review(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config(['livewire.temporary_file_upload.disk' => 'local', 'features.cabinet_hybrid' => false]);
        $disk = Storage::fake('local');
        $teacher = Teacher::factory()->create();
        $reviewer = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]);
        $student = User::factory()->create();
        $course = Course::factory()->create(['teacher_id' => $teacher->id, 'is_active' => true]);
        $lesson = Lesson::factory()->for($course)->free()->create([
            'homework_enabled' => true,
            'homework_prompt' => 'Синтетическое упражнение',
        ]);
        $lessonUrl = route('student.lesson', [$course->slug, $lesson->id]);
        $submitUrl = route('student.homework.store', [$course->slug, $lesson->id]);

        $this->actingAs($student)->from($lessonUrl)->post($submitUrl, [
            'action' => 'submit',
            'body' => 'Первое решение',
        ])->assertRedirect($lessonUrl);
        $submission = HomeworkSubmission::sole();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($reviewer);

        Livewire::test(ViewHomeworkSubmission::class, ['record' => $submission->id])->callAction('return', [
            'body' => 'Первый отзыв преподавателя',
            'feedback_files' => [UploadedFile::fake()->createWithContent('pravki.txt', 'First corrections')],
        ])->assertHasNoActionErrors();
        $this->assertSame(HomeworkSubmission::STATUS_NEEDS_REVISION, $submission->refresh()->status);
        $first = HomeworkComment::where('submission_id', $submission->id)
            ->where('body', 'Первый отзыв преподавателя')->sole()->files()->sole();
        $firstUrl = route('homework.file.download', $first);
        $this->assertSame('First corrections', $disk->get($first->path));

        $this->actingAs($student)->get($lessonUrl)->assertOk()
            ->assertSee($firstUrl, false)->assertSee('Первый отзыв преподавателя');
        $this->assertSame('First corrections', $this->get($firstUrl)->assertOk()->assertDownload('pravki.txt')->streamedContent());

        $this->from($lessonUrl)->post($submitUrl, [
            'action' => 'submit',
            'body' => 'Исправленное решение',
        ])->assertRedirect($lessonUrl);
        $this->assertSame(HomeworkSubmission::STATUS_SUBMITTED, $submission->refresh()->status);

        // A later review may contain files from different folders with the
        // same name, including the name used in the previous review.
        $this->actingAs($reviewer);
        Livewire::test(ViewHomeworkSubmission::class, ['record' => $submission->id])->callAction('accept', [
            'body' => 'Второй отзыв преподавателя',
            'feedback_files' => [
                UploadedFile::fake()->createWithContent('pravki.txt', 'Second and revised corrections'),
                UploadedFile::fake()->createWithContent('pravki.txt', 'Additional corrections'),
            ],
        ])->assertHasNoActionErrors();
        $this->assertSame(HomeworkSubmission::STATUS_ACCEPTED, $submission->refresh()->status);
        $secondFiles = HomeworkComment::where('submission_id', $submission->id)
            ->where('body', 'Второй отзыв преподавателя')->sole()->files()->orderBy('id')->get();
        $this->assertCount(2, $secondFiles);

        $page = $this->actingAs($student)->get($lessonUrl)->assertOk()
            ->assertSee('Первый отзыв преподавателя')->assertSee('Второй отзыв преподавателя');
        $expected = [
            [$first, 'First corrections'],
            [$secondFiles[0], 'Second and revised corrections'],
            [$secondFiles[1], 'Additional corrections'],
        ];
        foreach ($expected as [$file, $body]) {
            $url = route('homework.file.download', $file);
            $page->assertSee($url, false);
            $this->assertSame('pravki.txt', $file->original_name);
            $this->assertSame($body, $this->get($url)->assertOk()->assertDownload('pravki.txt')->streamedContent());
        }
        $this->assertCount(3, collect($expected)->map(fn (array $pair): string => $pair[0]->path)->unique());
        $this->assertDatabaseCount('homework_files', 3);
        $this->assertDatabaseCount('homework_submissions', 1);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }
}
