<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PhpZip\ZipFile;
use Tests\TestCase;

final class CourseMaterialsDuplicateNamesTest extends TestCase
{
    use RefreshDatabase;

    public function test_duplicate_basenames_keep_every_attachment_and_real_numbered_name_in_zip(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        Storage::fake('local');
        Storage::fake('public');
        $this->app->useStoragePath(Storage::disk('local')->path('archive-output'));

        $course = Course::factory()->create(['title' => 'Учебные материалы']);
        $group = Group::create(['name' => 'Фикстура группы']);
        $course->groups()->attach($group);
        $student = User::factory()->create();
        $student->groups()->attach($group);
        Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'group_id' => $group->id,
            'tariff' => 'full',
            'status' => 'paid',
            'is_conditional' => false,
        ]));

        $files = [
            'lesson-materials/fixture-a/конспект.txt' => "Первый текст\n",
            'lesson-materials/fixture-b/конспект.txt' => "Второй текст\n",
            'lesson-materials/fixture-c/конспект (2).txt' => "Самостоятельный файл с номером\n",
            'lesson-materials/fixture-d/конспект.txt' => "Третий текст с повторным именем\n",
            'lesson-materials/fixture-a/чтение' => "Текст без расширения\n",
            'lesson-materials/fixture-b/чтение' => "Другой текст без расширения\n",
            'lesson-materials/fixture-a/Ссылки на видео.txt' => "Ручной список\n",
            'lesson-materials/fixture-e/конспект.txt' => "Текст другого урока\n",
        ];
        // The second attachment uses the normal legacy array shape and public disk.
        $paths = array_keys($files);
        foreach ($files as $path => $content) {
            Storage::disk($path === $paths[1] ? 'public' : 'local')->put($path, $content);
        }
        Lesson::factory()->create([
            'course_id' => $course->id,
            'group_id' => $group->id,
            'title' => 'Одинаковый урок',
            'block_number' => 1,
            'attachments' => [$paths[0], ['path' => $paths[1]], ...array_slice($paths, 2, 5)],
            'youtube_url' => 'https://www.youtube.com/watch?v=fixtureid01',
        ]);
        Lesson::factory()->create([
            'course_id' => $course->id,
            'group_id' => $group->id,
            'title' => 'Одинаковый урок',
            'block_number' => 2,
            'attachments' => [$paths[7]],
        ]);

        $cacheKeys = [];
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$cacheKeys): void {
            if (str_starts_with($event->key, 'course_materials:')) {
                $cacheKeys[] = $event->key;
            }
        });

        $url = route('student.course.materials.download', $course->slug);
        $this->actingAs($student);
        $bytes = $this->streamBytes($this->get($url)->assertOk());
        $this->assertArchiveContents($bytes);

        $this->assertCount(1, $cacheKeys);
        $this->assertStringStartsWith('course_materials:v5:', $cacheKeys[0]);
        $this->assertSame($bytes, $this->streamBytes($this->get($url)->assertOk()));
        $this->assertCount(1, $cacheKeys);

        // A pre-fix incomplete archive with the same scope must not be served.
        $oldKey = str_replace('course_materials:v5:', 'course_materials:v4:', $cacheKeys[0]);
        $oldPath = Storage::disk('local')->path('old-incomplete.zip');
        $oldZip = new ZipFile;
        $oldZip->addFromString('incomplete.txt', 'Incomplete fixture');
        $oldZip->saveAsFile($oldPath);
        $oldZip->close();
        Cache::put($oldKey, $oldPath, now()->addHour());
        Cache::forget($cacheKeys[0]);

        $this->assertArchiveContents($this->streamBytes($this->get($url)->assertOk()));
        Http::assertNothingSent();
    }

    private function assertArchiveContents(string $bytes): void
    {
        $zip = (new ZipFile)->openFromString($bytes);
        try {
            $folder = 'Учебные материалы/';
            $first = $folder.'Урок 01 - Одинаковый урок/';
            $second = $folder.'Урок 02 - Одинаковый урок/';
            $expected = [
                $first.'конспект.txt' => "Первый текст\n",
                $first.'конспект (3).txt' => "Второй текст\n",
                $first.'конспект (2).txt' => "Самостоятельный файл с номером\n",
                $first.'конспект (4).txt' => "Третий текст с повторным именем\n",
                $first.'чтение' => "Текст без расширения\n",
                $first.'чтение (2)' => "Другой текст без расширения\n",
                $first.'Ссылки на видео.txt' => "Ручной список\n",
                $second.'конспект.txt' => "Текст другого урока\n",
            ];
            $generated = $folder.'Ссылки на видео.txt';
            $this->assertSame([...array_keys($expected), $generated], $zip->getListFiles());
            foreach ($expected as $name => $contents) {
                $this->assertSame($contents, $zip->getEntryContents($name), $name);
            }
            $this->assertStringContainsString('fixtureid01', $zip->getEntryContents($generated));
        } finally {
            $zip->close();
        }
    }

    private function streamBytes(TestResponse $response): string
    {
        $level = ob_get_level();
        ob_start();
        // The download callback clears the active buffer before streaming.
        ob_start();

        try {
            $response->baseResponse->sendContent();

            return (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}
