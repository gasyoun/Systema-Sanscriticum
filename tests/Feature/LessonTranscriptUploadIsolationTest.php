<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\LessonResource;
use App\Filament\Resources\LessonResource\Pages\EditLesson;
use App\Models\Course;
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

final class LessonTranscriptUploadIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_uploads_with_the_same_filename_keep_each_lessons_transcript(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        config(['livewire.temporary_file_upload.disk' => 'local']);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();

        $teacher = Teacher::factory()->create();
        $author = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        $first = Lesson::factory()->for($course)->create(['title' => 'Фикстура первого урока']);
        $second = Lesson::factory()->for($course)->create(['title' => 'Фикстура второго урока']);

        $transcript = fn (string $text): string => json_encode([
            'results' => ['channels' => [['alternatives' => [['transcript' => $text]]]]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $firstBytes = $transcript('Синтетическая расшифровка первого урока');
        $secondBytes = $transcript('Синтетическая расшифровка второго урока');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author);

        $upload = function (Lesson $lesson, string $bytes): string {
            $this->get(LessonResource::getUrl('edit', ['record' => $lesson]))->assertOk();
            Livewire::test(EditLesson::class, ['record' => $lesson->getRouteKey()])
                ->set('data.transcript_file', UploadedFile::fake()->createWithContent('lecture.json', $bytes))
                ->call('save')
                ->assertHasNoFormErrors();
            $path = (string) $lesson->fresh()->transcript_file;
            $this->assertStringStartsWith('transcripts/', $path);
            $this->assertStringEndsWith('.json', $path);
            Storage::disk('local')->assertExists($path);
            Storage::disk('public')->assertMissing($path);
            $this->assertSame($bytes, Storage::disk('local')->get($path));

            return $path;
        };

        $firstPath = $upload($first, $firstBytes);
        $secondPath = $upload($second, $secondBytes);

        // A later upload of a file with the same original name must not replace the first lesson's text.
        $this->assertSame($firstBytes, Storage::disk('local')->get($first->fresh()->transcript_file));
        $this->assertSame($secondBytes, Storage::disk('local')->get($second->fresh()->transcript_file));
        $this->assertNotSame($firstPath, $secondPath);

        foreach ([[$first, $firstPath], [$second, $secondPath]] as [$lesson, $path]) {
            $form = Livewire::test(EditLesson::class, ['record' => $lesson->getRouteKey()]);
            $this->assertContains($path, (array) $form->get('data.transcript_file'));
        }
    }
}
