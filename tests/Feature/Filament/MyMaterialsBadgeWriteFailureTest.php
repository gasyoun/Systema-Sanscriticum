<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\MyMaterials;
use App\Jobs\SendTelegramChatMessageJob;
use App\Models\Course;
use App\Models\CourseMaterialSubmission;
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
use League\Flysystem\UnableToWriteFile;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class MyMaterialsBadgeWriteFailureTest extends TestCase
{
    use RefreshDatabase;

    public static function storageFailures(): array
    {
        return [
            'non-throwing disk' => [false],
            'throwing disk' => [true],
        ];
    }

    #[DataProvider('storageFailures')]
    public function test_failed_badge_replacement_preserves_the_submission_and_allows_retry(bool $throws): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config([
            'design_assets.image_disk' => 'public',
            'livewire.temporary_file_upload.disk' => 'local',
            'services.telegram.curators_chat_id' => 'fixture-chat',
        ]);
        $disk = Storage::fake('public');
        Storage::fake('local');
        $teacher = Teacher::factory()->create();
        $user = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]);
        $course = Course::factory()->create([
            'teacher_id' => $teacher->id,
            'teacher_notes' => 'Уже опубликованный конспект',
            'video_announce_url' => null,
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($user);

        Livewire::test(MyMaterials::class)->callTableAction('submit', $course, [
            'video_announce_url' => 'https://www.youtube.com/watch?v=abc12345678',
            'notes' => 'Первый конспект',
            'badge' => [UploadedFile::fake()->image('previous.jpg', 800, 600)],
        ])->assertHasNoTableActionErrors()->assertNotified('Заявка отправлена куратору');
        $submission = CourseMaterialSubmission::sole();
        $saved = $submission->getAttributes();
        $oldPath = $submission->badge_path;
        $disk->assertExists($oldPath);
        $oldBytes = $disk->get($oldPath);
        Queue::assertPushed(SendTelegramChatMessageJob::class, 1);

        // Fault injection at the destination only. Livewire's temporary file
        // is readable, but the normal write API on the public disk fails.
        $fault = Mockery::mock($disk);
        $write = $fault->shouldReceive('put')->once()
            ->withArgs(fn (string $path): bool => str_starts_with($path, 'course-material-submissions/'));
        if ($throws) {
            $write->andThrow(UnableToWriteFile::atLocation('fixture'));
        } else {
            $write->andReturnUsing(function (string $path) use ($disk): bool {
                $disk->put($path, 'partial write');

                return false;
            });
        }
        Storage::set('public', $fault);
        try {
            $retry = Livewire::test(MyMaterials::class)->callTableAction('submit', $course, [
                'video_announce_url' => 'https://www.youtube.com/watch?v=def98765432',
                'notes' => 'Обновлённый конспект',
                'badge' => [UploadedFile::fake()->image('replacement.jpg', 800, 600)],
            ]);
        } finally {
            Storage::set('public', $disk);
        }

        $this->assertSame($saved, $submission->refresh()->getAttributes());
        $disk->assertExists($oldPath);
        $this->assertSame($oldBytes, $disk->get($oldPath));
        $this->assertSame([$oldPath], $disk->allFiles('course-material-submissions'));
        $retry->assertHasTableActionErrors(['badge'])
            ->assertSee('Не удалось сохранить бейдж.')
            ->assertTableActionMounted('submit')
            ->assertTableActionDataSet([
                'video_announce_url' => 'https://www.youtube.com/watch?v=def98765432',
                'notes' => 'Обновлённый конспект',
            ])
            ->assertNotNotified('Заявка отправлена куратору');
        Queue::assertPushed(SendTelegramChatMessageJob::class, 1);

        // The temporary upload and typed fields are still available. Once the
        // disk recovers, the user can submit again without retyping the form.
        $retry->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertNotified('Заявка отправлена куратору');
        $submission->refresh();
        $this->assertNotSame($oldPath, $submission->badge_path);
        $this->assertSame('replacement.jpg', $submission->badge_original_name);
        $this->assertSame('Обновлённый конспект', $submission->notes);
        $this->assertSame('https://www.youtube.com/watch?v=def98765432', $submission->video_announce_url);
        $disk->assertExists($submission->badge_path);
        $disk->assertMissing($oldPath);
        $this->assertSame([$submission->badge_path], $disk->allFiles('course-material-submissions'));
        $this->assertDatabaseCount('course_material_submissions', 1);
        $this->assertSame(CourseMaterialSubmission::STATUS_ACCEPTED, $submission->status);
        $this->assertSame('Уже опубликованный конспект', $course->refresh()->teacher_notes);
        $this->assertNull($course->video_announce_url);
        $this->assertDatabaseCount('course_design_assets', 0);
        Queue::assertPushed(SendTelegramChatMessageJob::class, 2);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }
}
