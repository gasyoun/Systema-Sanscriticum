<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Imports\LessonImporter;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
}
