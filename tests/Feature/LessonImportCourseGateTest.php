<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Imports\LessonImporter;
use App\Filament\Resources\LessonResource\Pages\ListLessons;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Actions\Imports\Models\Import;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class LessonImportCourseGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_import_cannot_move_or_rewrite_another_teachers_lesson(): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        [$teacherUser, $ownCourse, $foreignLesson] = $this->courses();

        $csv = "course,title,block_number,lesson_date,topic,youtube_url\n"
            .$ownCourse->title.",Переписанный чужой урок,2,2026-10-01,Чужая тема,https://youtu.be/foreign-gate-lesson\n";

        Livewire::actingAs($teacherUser)
            ->test(ListLessons::class)
            ->callAction('import', data: [
                'file' => UploadedFile::fake()->createWithContent('lessons.csv', $csv),
                'columnMap' => [
                    'course' => 'course',
                    'title' => 'title',
                    'block_number' => 'block_number',
                    'lesson_date' => 'lesson_date',
                    'topic' => 'topic',
                    'youtube_url' => 'youtube_url',
                ],
            ]);

        $foreignCourseId = $foreignLesson->course_id;
        $foreignLesson->refresh();
        $this->assertSame((int) $foreignCourseId, (int) $foreignLesson->course_id);
        $this->assertSame('Чужой урок', $foreignLesson->title);
        $this->assertSame('Секретная тема', $foreignLesson->topic);
        $this->assertSame(0, Lesson::query()->where('course_id', $ownCourse->id)->count());
    }

    public function test_teacher_can_still_import_a_lesson_into_their_own_course(): void
    {
        Bus::fake();
        Http::preventStrayRequests();

        [$teacherUser, $ownCourse] = $this->courses();
        $this->actingAs($teacherUser);

        $columns = ['course', 'title', 'block_number', 'lesson_date', 'topic', 'youtube_url'];
        $importer = new LessonImporter(new Import, array_combine($columns, $columns), []);
        $importer([
            'course' => $ownCourse->title,
            'title' => 'Свой новый урок',
            'block_number' => '1',
            'lesson_date' => '2026-09-01',
            'topic' => 'Своя тема',
            'youtube_url' => 'https://youtu.be/own-gate-lesson',
        ]);

        $lesson = Lesson::query()->where('course_id', $ownCourse->id)->sole();
        $this->assertSame('Свой новый урок', $lesson->title);
        $this->assertSame('Своя тема', $lesson->topic);
    }

    /**
     * @return array{0: User, 1: Course, 2: Lesson}
     */
    private function courses(): array
    {
        $owner = Teacher::factory()->create();
        $foreign = Teacher::factory()->create();
        $ownCourse = Course::factory()->create([
            'title' => 'Свой курс импорта',
            'teacher_id' => $owner->id,
        ]);
        $foreignCourse = Course::factory()->create([
            'title' => 'Чужой курс импорта',
            'teacher_id' => $foreign->id,
        ]);
        $foreignLesson = Lesson::factory()->create([
            'course_id' => $foreignCourse->id,
            'title' => 'Чужой урок',
            'topic' => 'Секретная тема',
            'youtube_url' => 'https://youtu.be/foreign-gate-lesson',
            'block_number' => 1,
            'lesson_date' => '2026-09-01',
        ]);
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'is_admin' => false,
            'teacher_id' => $owner->id,
        ]);

        return [$teacherUser, $ownCourse, $foreignLesson];
    }
}
