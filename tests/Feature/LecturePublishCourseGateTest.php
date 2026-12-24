<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Editor\Resources\LectureDraftResource\Pages\EditLectureDraft;
use App\Models\Course;
use App\Models\LectureDraft;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Lecture\LecturePublisher;
use App\Services\Lecture\LectureStorage;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

final class LecturePublishCourseGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_editor_cannot_publish_a_course_draft_onto_another_courses_lesson(): void
    {
        [$editor, $draft, $ownLesson, $foreignLesson] = $this->builtDraft();
        $original = $foreignLesson->transcript_file;

        Filament::setCurrentPanel(Filament::getPanel('editor'));

        Livewire::actingAs($editor)
            ->test(EditLectureDraft::class, ['record' => $draft->getRouteKey()])
            ->callAction('publish', ['lesson_id' => $foreignLesson->id])
            ->assertNotified('Ошибка публикации');

        $this->assertSame(LectureDraft::STATUS_BUILT, $draft->fresh()->status);
        $this->assertNull($draft->fresh()->lesson_id);
        $this->assertSame($original, $foreignLesson->fresh()->transcript_file);
        $this->assertFileDoesNotExist(public_path('lectures/'.$draft->slug.'/index.html'));
        $this->assertNotNull($ownLesson->id);
    }

    public function test_publisher_rejects_a_foreign_lesson_before_replacing_its_transcript(): void
    {
        [, $draft, , $foreignLesson] = $this->builtDraft();
        $original = $foreignLesson->transcript_file;

        try {
            app(LecturePublisher::class)->publish($draft, $foreignLesson->id);
            $this->fail('Публикация на урок другого курса должна быть отклонена.');
        } catch (RuntimeException $e) {
            $this->assertSame('Этот урок не относится к курсу черновика.', $e->getMessage());
        }

        $this->assertSame(LectureDraft::STATUS_BUILT, $draft->fresh()->status);
        $this->assertSame($original, $foreignLesson->fresh()->transcript_file);
    }

    public function test_editor_can_publish_onto_a_lesson_of_the_draft_course(): void
    {
        [$editor, $draft, $ownLesson] = $this->builtDraft();

        Filament::setCurrentPanel(Filament::getPanel('editor'));

        Livewire::actingAs($editor)
            ->test(EditLectureDraft::class, ['record' => $draft->getRouteKey()])
            ->callAction('publish', ['lesson_id' => $ownLesson->id])
            ->assertNotified('Лекция опубликована');

        $this->assertSame(LectureDraft::STATUS_PUBLISHED, $draft->fresh()->status);
        $this->assertSame($ownLesson->id, $draft->fresh()->lesson_id);
        $this->assertSame('/lectures/'.$draft->slug.'/index.html', $ownLesson->fresh()->transcript_file);
    }

    /**
     * @return array{0: User, 1: LectureDraft, 2: Lesson, 3: Lesson}
     */
    private function builtDraft(): array
    {
        $editor = User::factory()->create([
            'is_admin' => false,
            'is_lecture_editor' => true,
        ]);
        $ownCourse = Course::factory()->create(['title' => 'Курс черновика']);
        $foreignCourse = Course::factory()->create(['title' => 'Чужой курс лекции']);
        $ownLesson = Lesson::factory()->for($ownCourse)->create([
            'title' => 'Свой урок лекции',
            'transcript_file' => 'transcripts/original-own.json',
        ]);
        $foreignLesson = Lesson::factory()->for($foreignCourse)->create([
            'title' => 'Чужой урок лекции',
            'transcript_file' => 'transcripts/original-foreign.json',
        ]);
        $draft = LectureDraft::create([
            'title' => 'Черновик редактора',
            'slug' => 'editor-draft-gate',
            'status' => LectureDraft::STATUS_BUILT,
            'course_id' => $ownCourse->id,
            'created_by' => $editor->id,
        ]);

        $dir = app(LectureStorage::class)->absoluteWorkingDir($draft).DIRECTORY_SEPARATOR.'output';
        File::ensureDirectoryExists($dir);
        File::put($dir.DIRECTORY_SEPARATOR.'lecture.html', '<html><body>gate lecture</body></html>');
        $draft->forceFill([
            'output_html_path' => 'lectures/'.$draft->id.'/output/lecture.html',
        ])->save();

        return [$editor, $draft->fresh(), $ownLesson, $foreignLesson];
    }
}
