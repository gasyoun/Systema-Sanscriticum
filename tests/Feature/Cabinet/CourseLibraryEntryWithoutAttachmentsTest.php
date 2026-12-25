<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\Course;
use App\Models\CourseMaterial;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class CourseLibraryEntryWithoutAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_bibliography_remains_reachable_independently_of_downloadable_lesson_files(): void
    {
        config(['features.course_library' => true, 'features.cabinet_hybrid' => false]);
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $course = Course::factory()->create(['slug' => 'library-no-files-fixture']);
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        $student = User::factory()->create();
        $student->groups()->attach($group->id);
        $lesson = Lesson::factory()->for($course)->free()->create([
            'group_id' => $group->id,
            'is_preview' => true,
            'attachments' => [],
        ]);

        $source = 'https://library-fixture.invalid/bibliography.pdf';
        CourseMaterial::create([
            'course_id' => $course->id,
            'title' => 'Синтетическая библиография без вложений',
            'source_url' => $source,
            'is_visible' => true,
        ]);

        Redis::shouldReceive('set')->with('activity:throttled:'.$student->id, '1', 'EX', 60, 'NX')->andReturn(false);
        $this->actingAs($student);
        $courseUrl = route('student.course', $course->slug);
        $libraryUrl = route('student.course.library', $course->slug);
        $zipUrl = route('student.course.materials.download', $course->slug);

        // The bibliography exists and is already available by its legitimate URL.
        $this->get($libraryUrl)->assertOk()->assertSeeText('Синтетическая библиография без вложений');

        // Start from the ordinary course page: the ZIP button must not be a prerequisite.
        $page = $this->courseMain($courseUrl);
        $this->assertCount(0, $page->filter('a[href="'.$zipUrl.'"]'));
        $entry = $page->selectLink('Библиотека курса');
        $this->assertCount(1, $entry);
        $this->assertSame($libraryUrl, $entry->attr('href'));

        $library = new Crawler($this->get($entry->attr('href'))->assertOk()
            ->assertViewIs('student.course-library')->getContent());
        $this->assertCount(1, $library->filter('main a[href="'.$source.'"]'));
        $back = $library->filter('main')->selectLink('К курсу');
        $this->assertCount(1, $back);
        $this->assertSame($courseUrl, $back->attr('href'));
        $this->assertCount(1, $this->courseMain($back->attr('href'))->filter('a[href="'.$libraryUrl.'"]'));

        // With attachments, both independent entries are present.
        $lesson->update(['attachments' => ['https://library-fixture.invalid/optional-course-handout.pdf']]);
        $page = $this->courseMain($courseUrl);
        $this->assertCount(1, $page->filter('a[href="'.$libraryUrl.'"]'));
        $this->assertCount(1, $page->filter('a[href="'.$zipUrl.'"]'));

        // Turning off the library preserves the separate ZIP behavior and old 404.
        config(['features.course_library' => false]);
        $page = $this->courseMain($courseUrl);
        $this->assertCount(0, $page->filter('a[href="'.$libraryUrl.'"]'));
        $this->assertCount(1, $page->filter('a[href="'.$zipUrl.'"]'));
        $this->get($libraryUrl)->assertNotFound();

        $lesson->update(['attachments' => []]);
        $page = $this->courseMain($courseUrl);
        $this->assertCount(0, $page->filter('a[href="'.$libraryUrl.'"]'));
        $this->assertCount(0, $page->filter('a[href="'.$zipUrl.'"]'));

        $this->assertDatabaseCount('activity_events', 0);
        $this->assertDatabaseCount('user_sessions', 0);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    private function courseMain(string $url): Crawler
    {
        return (new Crawler($this->get($url)->assertOk()->assertViewIs('student.course')->getContent()))
            ->filter('main');
    }
}
