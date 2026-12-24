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
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class CourseLibraryReturnNavigationTest extends TestCase
{
    use RefreshDatabase;

    public static function libraries(): array
    {
        return [
            'classic empty' => [false, false],
            'classic with literature' => [false, true],
            'hybrid empty' => [true, false],
            'hybrid with literature' => [true, true],
        ];
    }

    #[DataProvider('libraries')]
    public function test_direct_library_entry_has_a_native_link_back_to_its_course(bool $hybrid, bool $populated): void
    {
        config(['features.course_library' => true, 'features.cabinet_hybrid' => $hybrid]);
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $course = Course::factory()->create(['slug' => 'library-return-fixture']);
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        $student = User::factory()->create();
        $student->groups()->attach($group->id);
        Lesson::factory()->for($course)->free()->create([
            'group_id' => $group->id,
            'is_preview' => true,
            'attachments' => ['https://library-fixture.invalid/optional-course-handout.pdf'],
        ]);

        $materialUrl = 'https://library-fixture.invalid/bibliography.pdf';
        if ($populated) {
            CourseMaterial::create([
                'course_id' => $course->id,
                'title' => 'Синтетическая библиография курса',
                'source_url' => $materialUrl,
                'is_visible' => true,
            ]);
        }

        $libraryUrl = route('student.course.library', $course->slug);
        $courseUrl = route('student.course', $course->slug);
        $this->get($libraryUrl)->assertRedirect(route('login'));
        Redis::shouldReceive('set')->with('activity:throttled:'.$student->id, '1', 'EX', 60, 'NX')->andReturn(false);
        $library = $this->actingAs($student)->get($libraryUrl)->assertOk()->assertViewIs('student.course-library');
        $libraryMain = (new Crawler($library->getContent()))->filter('main');
        $back = $libraryMain->selectLink('К курсу');
        self::assertCount(1, $back);
        self::assertSame($courseUrl, $back->attr('href'));
        self::assertNull($back->attr('target'));

        if ($populated) {
            $material = $libraryMain->filter('a[href="'.$materialUrl.'"]');
            self::assertCount(1, $material);
            self::assertSame('_blank', $material->attr('target'));
            self::assertSame('noopener noreferrer', $material->attr('rel'));
            $library->assertSee('Синтетическая библиография курса');
        } else {
            $library->assertSee('Библиотека пока пуста');
        }

        $coursePage = $this->get($back->attr('href'))->assertOk()->assertViewIs($hybrid ? 'student.hybrid.course' : 'student.course');
        $libraryEntry = (new Crawler($coursePage->getContent()))->filter('main')->selectLink('Библиотека курса');
        self::assertCount(1, $libraryEntry);
        self::assertSame($libraryUrl, $libraryEntry->attr('href'));
        $this->assertDatabaseCount('activity_events', 0);
        $this->assertDatabaseCount('user_sessions', 0);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
