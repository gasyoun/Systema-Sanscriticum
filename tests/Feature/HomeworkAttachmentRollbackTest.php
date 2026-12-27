<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\HomeworkComment;
use App\Models\HomeworkFile;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class HomeworkAttachmentRollbackTest extends TestCase
{
    use RefreshDatabase;

    private const ANSWER = 'Synthetic homework answer';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        Storage::fake('local');
    }

    private function draftAttachment(): HomeworkFile
    {
        $course = Course::factory()->create();
        $lesson = Lesson::factory()->for($course)->free()->create([
            'homework_enabled' => true,
            'homework_prompt' => 'Задание',
        ]);
        $student = User::factory()->create();
        $this->actingAs($student)->post(route('student.homework.store', [$course->slug, $lesson->id]), [
            'action' => 'draft',
            'body' => 'Synthetic draft',
            'files' => [UploadedFile::fake()->createWithContent('answer.txt', self::ANSWER)],
        ])->assertRedirect();

        $file = $student->homeworkSubmissions()->where('lesson_id', $lesson->id)->firstOrFail()
            ->comments()->firstOrFail()->files()->firstOrFail();
        $this->assertSame(self::ANSWER, Storage::disk('local')->get($file->path));

        return $file;
    }

    public function test_a_failed_deletion_note_does_not_destroy_the_homework_file(): void
    {
        $file = $this->draftAttachment();

        Event::listen('eloquent.creating: '.HomeworkComment::class, function (HomeworkComment $comment): void {
            if ($comment->type === HomeworkComment::TYPE_MESSAGE) {
                throw new RuntimeException('Synthetic failure writing the deletion note');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->delete(route('homework.file.destroy', $file));
            $this->fail('The deletion note failure should roll back the deletion.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic failure writing the deletion note', $exception->getMessage());
        }

        $this->assertDatabaseHas('homework_files', ['id' => $file->id, 'path' => $file->path]);
        Storage::disk('local')->assertExists($file->path);
        $this->assertSame(self::ANSWER, Storage::disk('local')->get($file->path));
    }

    public function test_deletion_waits_for_the_outer_commit_and_does_not_touch_other_files(): void
    {
        $file = $this->draftAttachment();
        Storage::disk('local')->put('unrelated.txt', 'Keep me');

        // RefreshDatabase has its own wrapping transaction. Add an explicit
        // application-level outer transaction inside it, like a batch deletion.
        DB::beginTransaction();
        try {
            $this->delete(route('homework.file.destroy', $file))->assertRedirect();
            $this->assertDatabaseMissing('homework_files', ['id' => $file->id]);
            Storage::disk('local')->assertExists($file->path);
        } finally {
            DB::rollBack();
        }

        $this->assertDatabaseHas('homework_files', ['id' => $file->id]);
        $this->assertSame(self::ANSWER, Storage::disk('local')->get($file->path));

        DB::beginTransaction();
        try {
            $this->delete(route('homework.file.destroy', $file->fresh()))->assertRedirect();
            Storage::disk('local')->assertExists($file->path);
        } catch (\Throwable $exception) {
            DB::rollBack();
            throw $exception;
        }

        DB::commit();

        $this->assertDatabaseMissing('homework_files', ['id' => $file->id]);
        Storage::disk('local')->assertMissing($file->path);
        $this->assertSame('Keep me', Storage::disk('local')->get('unrelated.txt'));
    }
}
