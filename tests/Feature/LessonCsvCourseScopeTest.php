<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Imports\LessonImporter;
use App\Filament\Resources\LessonResource\Pages\EditLesson;
use App\Filament\Resources\LessonResource\Pages\ListLessons;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\Models\Import;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class LessonCsvCourseScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_different_blocks_dates_and_video_keys_preserve_independent_lessons(): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_admin' => true]));
        $course = Course::factory()->create(['title' => 'Синтетический курс']);
        $columns = ['course', 'title', 'block_number', 'lesson_date', 'topic', 'youtube_url', 'rutube_url'];
        $importer = new LessonImporter(new Import, array_combine($columns, $columns), []);
        $row = [
            'course' => $course->title,
            'title' => 'Повторяющийся заголовок',
            'block_number' => '1',
            'lesson_date' => '2026-09-01',
            'topic' => 'Тема',
            'youtube_url' => '',
            'rutube_url' => '',
        ];
        foreach ([[], ['block_number' => '2'], ['lesson_date' => '2026-09-08']] as $override) {
            $importer(array_replace($row, $override));
        }
        $this->assertSame(3, Lesson::where('course_id', $course->id)->count());

        foreach (['youtube_url' => 'https://youtu.be/synthetic', 'rutube_url' => 'https://rutube.ru/video/synthetic/'] as $field => $url) {
            $videoRow = array_replace($row, [$field => $url]);
            $importer($videoRow);
            $video = Lesson::where($field, $url)->sole();
            $importer(array_replace($videoRow, ['topic' => 'Видео уточнено']));
            $this->assertSame('Видео уточнено', $video->fresh()->topic);
        }
        $this->assertSame(5, Lesson::where('course_id', $course->id)->count());
    }

    public function test_same_title_block_and_date_in_another_course_do_not_overwrite_a_lesson(): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_admin' => true]));
        $firstCourse = Course::factory()->create(['title' => 'Синтетический курс А']);
        $secondCourse = Course::factory()->create(['title' => 'Синтетический курс Б']);
        $title = 'Первый урок';
        $date = '2026-09-01';
        $first = Lesson::factory()->create([
            'course_id' => $firstCourse->id,
            'title' => $title,
            'block_number' => 1,
            'lesson_date' => $date,
            'youtube_url' => null,
            'rutube_url' => null,
            'topic' => 'Исходная тема',
        ]);
        // MySQL DATE stores the date without the time component. Mirror that in SQLite.
        DB::table('lessons')->where('id', $first->id)->update(['lesson_date' => $date]);
        $columns = ['course', 'title', 'block_number', 'lesson_date', 'topic'];
        $map = array_combine($columns, $columns);
        $importer = new LessonImporter(new Import, $map, []);
        $row = [
            'course' => $secondCourse->title,
            'title' => $title,
            'block_number' => '1',
            'lesson_date' => $date,
            'topic' => 'Новая тема',
        ];

        $importer($row);
        $this->assertSame($firstCourse->id, (int) $first->fresh()->course_id);
        $this->assertSame('Исходная тема', $first->fresh()->topic);
        $second = Lesson::where('course_id', $secondCourse->id)->sole();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('Новая тема', $second->topic);

        $importer(array_replace($row, ['topic' => 'Уточнённая тема']));
        $this->assertSame(2, Lesson::whereIn('course_id', [$firstCourse->id, $secondCourse->id])->count());
        $this->assertSame('Уточнённая тема', $second->fresh()->topic);
        $this->assertSame('Исходная тема', $first->fresh()->topic);
    }

    #[DataProvider('videoFields')]
    public function test_a_shared_video_url_in_two_own_courses_keeps_both_lessons(string $field, string $url): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        Mail::fake();
        Storage::fake('local');
        Storage::fake('public');

        $teacher = Teacher::create(['name' => 'Преподаватель фиктивных курсов', 'email' => 'fixture-import@example.test']);
        $source = Course::factory()->create(['title' => 'Учебный курс А', 'teacher_id' => $teacher->id]);
        $target = Course::factory()->create(['title' => 'Учебный курс Б', 'teacher_id' => $teacher->id]);
        $author = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author);

        $original = Lesson::factory()->for($source)->create([
            'title' => 'Исходный урок',
            'topic' => 'Исправленная автором исходная тема',
            'content_html' => '<p>Самостоятельный учебный текст первого курса</p>',
            'sort_order' => 4,
            $field => $url,
        ]);
        $storedBody = $original->fresh()->content_html;
        $columns = ['course', 'title', 'block_number', 'lesson_date', 'topic', 'youtube_url', 'rutube_url'];
        $importer = new LessonImporter(new Import, array_combine($columns, $columns), []);
        $row = array_replace([
            'course' => $target->title,
            'title' => 'Новая версия урока',
            'block_number' => '1',
            'lesson_date' => '2026-09-10',
            'topic' => 'Тема второго курса',
            'youtube_url' => '',
            'rutube_url' => '',
        ], [$field => $url]);

        $importer($row);
        $sourceTable = Livewire::test(ListLessons::class)->filterTable('course_id', $source->id);
        $freshOriginal = $original->fresh();
        $this->assertSame(
            [[$original->id], $source->id, 'Исправленная автором исходная тема'],
            [$sourceTable->instance()->getTableRecords()->pluck('id')->all(), (int) $freshOriginal->course_id, $freshOriginal->topic],
        );
        $sourceTable->assertCanSeeTableRecords([$original]);
        $this->assertSame($storedBody, $freshOriginal->content_html);
        $this->assertSame(4, $freshOriginal->sort_order);

        $second = Lesson::query()->where('course_id', $target->id)->sole();
        $this->assertNotSame($original->id, $second->id);
        $this->assertSame($url, $second->{$field});
        Livewire::test(ListLessons::class)->filterTable('course_id', $target->id)
            ->assertCanSeeTableRecords([$second]);

        $importer(array_replace($row, ['topic' => 'Уточнённая тема второго курса']));
        $this->assertSame($second->id, Lesson::where('course_id', $target->id)->sole()->id);
        $this->assertSame(2, Lesson::whereIn('course_id', [$source->id, $target->id])->count());
        Livewire::test(EditLesson::class, ['record' => $second->getRouteKey()])
            ->assertFormSet(['topic' => 'Уточнённая тема второго курса']);
        Livewire::test(EditLesson::class, ['record' => $original->getRouteKey()])
            ->assertFormSet(['topic' => 'Исправленная автором исходная тема']);
        $this->assertSame($storedBody, $original->fresh()->content_html);
    }

    public static function videoFields(): array
    {
        return [
            'YouTube' => ['youtube_url', 'https://youtu.be/fixture-copy'],
            'RuTube' => ['rutube_url', 'https://rutube.ru/video/fixture-copy/'],
        ];
    }

    public function test_existing_video_update_without_a_course_mapping_keeps_its_course(): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_admin' => true]));
        $course = Course::factory()->create();
        $unmappedCourse = Course::factory()->create(['title' => 'Несопоставленный столбец курса']);
        $lesson = Lesson::factory()->for($course)->create([
            'youtube_url' => 'https://youtu.be/fixture-existing',
            'topic' => 'Исходная тема',
        ]);
        $columns = ['title', 'block_number', 'lesson_date', 'topic', 'youtube_url'];
        $importer = new LessonImporter(new Import, array_combine($columns, $columns), []);
        $importer([
            'course' => $unmappedCourse->title, // This CSV column was not mapped.
            'title' => $lesson->title,
            'block_number' => (string) $lesson->block_number,
            'lesson_date' => '2026-09-10',
            'topic' => 'Уточнение',
            'youtube_url' => $lesson->youtube_url,
        ]);

        $this->assertSame($course->id, (int) $lesson->fresh()->course_id);
        $this->assertSame('Уточнение', $lesson->fresh()->topic);
        $this->assertSame($lesson->id, Lesson::where('course_id', $course->id)->sole()->id);
    }

    public static function invalidLessonDates(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['   '],
            'not a date' => ['not-a-date'],
            'russian february overflow' => ['31.02.2026'],
            'iso february overflow' => ['2026-02-30'],
        ];
    }

    #[DataProvider('invalidLessonDates')]
    public function test_invalid_or_empty_lesson_dates_fail_the_row_without_creating_a_lesson(string $date): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_admin' => true]));
        $course = Course::factory()->create(['title' => 'Синтетический курс дат']);
        $columns = ['course', 'title', 'block_number', 'lesson_date'];
        $importer = new LessonImporter(new Import, array_combine($columns, $columns), []);
        $row = [
            'course' => $course->title,
            'title' => 'Урок с некорректной датой',
            'block_number' => '1',
            'lesson_date' => $date,
        ];

        try {
            $importer($row);
            $this->fail('Ожидался RowImportFailedException для даты «'.$date.'».');
        } catch (RowImportFailedException) {
            // Ожидаемый отказ строки: Filament запишет её в отчёт об ошибках импорта.
        }

        $this->assertDatabaseCount('lessons', 0);
    }
}
