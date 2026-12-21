<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\HomeworkSubmissionResource;
use App\Models\Course;
use App\Models\HomeworkComment;
use App\Models\HomeworkSubmission;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HomeworkThreadReadQueriesTest extends TestCase
{
    use RefreshDatabase;

    public static function threadContents(): array
    {
        return [
            'empty thread' => [false],
            'only text' => [true],
        ];
    }

    #[DataProvider('threadContents')]
    public function test_review_get_reuses_the_thread_already_loaded_for_file_availability(bool $withComments): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Storage::shouldReceive('disk')->never();

        [$teacher, $submission] = $this->thread($withComments);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($teacher);

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $response = $this->get(HomeworkSubmissionResource::getUrl('view', ['record' => $submission]));
            $queries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $response->assertOk()->assertSee('Учебный урок');
        if ($withComments) {
            $response->assertSeeInOrder([
                'Учебная отправка',
                'Учебная обратная связь',
                'Учебное уточнение',
            ]);
        } else {
            $response->assertSee('Пока нет сообщений.');
        }

        $this->assertCount(1, preg_grep('/^\s*select\s+\*\s+from\s+["\x60]?homework_comments\b/i', $queries));
        $this->assertCount($withComments ? 1 : 0, preg_grep('/^\s*select\s+\*\s+from\s+["\x60]?homework_files\b/i', $queries));
        Queue::assertNothingPushed();
    }

    private function thread(bool $withComments): array
    {
        $teacher = Teacher::create(['name' => 'Учебный преподаватель']);
        $actor = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]);
        $student = User::factory()->create(['name' => 'Учебный ученик']);
        $course = Course::factory()->create(['teacher_id' => $teacher->id, 'title' => 'Учебный курс']);
        $lesson = Lesson::factory()->for($course)->create(['title' => 'Учебный урок']);

        $submission = HomeworkSubmission::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'last_activity_at' => now(),
            'status' => HomeworkSubmission::STATUS_SUBMITTED,
        ]);

        if ($withComments) {
            foreach ([
                [HomeworkComment::TYPE_SUBMISSION, HomeworkComment::ROLE_STUDENT, $student->id, 'Учебная отправка'],
                [HomeworkComment::TYPE_REVIEW, HomeworkComment::ROLE_TEACHER, $actor->id, 'Учебная обратная связь'],
                [HomeworkComment::TYPE_MESSAGE, HomeworkComment::ROLE_STUDENT, $student->id, 'Учебное уточнение'],
            ] as $i => [$type, $role, $author, $body]) {
                HomeworkComment::forceCreate([
                    'submission_id' => $submission->id,
                    'author_id' => $author,
                    'author_role' => $role,
                    'type' => $type,
                    'body' => $body,
                    'created_at' => now()->subMinutes(3 - $i),
                ]);
            }
        }

        return [$actor, $submission];
    }
}
