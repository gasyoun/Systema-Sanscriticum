<?php

declare(strict_types=1);

namespace Tests\Feature\Homework;

use App\Mail\HomeworkSubmittedMail;
use App\Models\Course;
use App\Models\HomeworkFile;
use App\Models\HomeworkSubmission;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LatestUploadedFileSetTest extends TestCase
{
    use RefreshDatabase;

    public static function retries(): array
    {
        return [
            'retry latest part' => ['part-2.txt', true, 1],
            'retry latest part from the same second' => ['part-2.txt', true, 0],
            'corrected earlier part with the same name and size' => ['part-1.txt', false, 1],
        ];
    }

    #[DataProvider('retries')]
    public function test_student_update_is_compared_to_the_most_recent_submission(
        string $filename,
        bool $isDuplicate,
        int $minutes,
    ): void {
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        Storage::fake('local');

        $teacher = Teacher::create(['name' => 'Преподаватель', 'email' => 'teacher@example.test']);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        $lesson = Lesson::factory()->for($course)->create([
            'homework_enabled' => true,
            'homework_prompt' => 'Пришлите решение по частям',
            'is_free' => true,
            'block_number' => 2,
        ]);
        $password = fake()->password();
        $student = User::factory()->create(['password' => Hash::make($password)]);

        $this->post(route('login.post'), ['email' => $student->email, 'password' => $password])
            ->assertRedirect();
        $this->assertAuthenticatedAs($student);
        $url = route('student.lesson', [$course->slug, $lesson->id]);
        $action = route('student.homework.store', [$course->slug, $lesson->id]);
        $this->get($url)->assertOk()->assertSee('action="'.$action.'"', false);

        $this->freezeSecond();
        $upload = fn (string $name, int $version) => $this->from($url)->post($action, [
            'action' => 'submit',
            'files' => [UploadedFile::fake()->createWithContent($name, "Ответ на упражнение: $version\n")],
        ]);
        $upload('part-1.txt', 1)->assertRedirect($url)->assertSessionHas('success');
        // Real updates are not necessarily in the same database timestamp second.
        $this->travel($minutes)->minutes();
        $upload('part-2.txt', 2)->assertRedirect($url)->assertSessionHas('success');
        $this->get($url)->assertOk()->assertSee('Обновить работу');
        $this->travel(1)->minute();

        $retry = $upload($filename, $isDuplicate ? 2 : 3)->assertRedirect($url);
        $count = $isDuplicate ? 2 : 3;
        $submission = HomeworkSubmission::sole();
        $this->assertSame(HomeworkSubmission::STATUS_SUBMITTED, $submission->status);
        $this->assertSame($count, $submission->comments()->count());
        $this->assertSame($count, HomeworkFile::count());
        if ($isDuplicate) {
            $retry->assertSessionHas('error', fn ($error) => str_contains((string) $error, 'уже приняты'));
        } else {
            $retry->assertSessionHas('success', fn ($success) => str_contains((string) $success, 'Работа обновлена'));
        }
        Mail::assertQueued(HomeworkSubmittedMail::class, $count);
    }
}
