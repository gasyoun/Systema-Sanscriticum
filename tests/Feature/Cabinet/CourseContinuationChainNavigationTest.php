<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class CourseContinuationChainNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
    }

    public static function layouts(): array
    {
        return ['legacy' => [false], 'hybrid' => [true]];
    }

    private function chain(User $student, bool $enrolledInPrevious): array
    {
        $previous = null;
        $courses = [];
        $lessons = [];
        foreach ([1, 13, 25] as $number) {
            $course = Course::factory()->create([
                'title' => 'Учебная часть '.$number,
                'slug' => 'fixture-continuation-'.$number,
                'predecessor_course_id' => $previous?->id,
                'continues_from_lesson' => $previous ? $number : null,
            ]);
            $group = Group::factory()->create();
            $course->groups()->attach($group->id);
            if ($enrolledInPrevious || $number === 25) {
                $student->groups()->attach($group->id);
            }
            $lesson = Lesson::factory()->for($course)->free()->create([
                'title' => $number.'-е занятие: учебный пример',
                'sort_order' => 1,
                'group_id' => $group->id,
            ]);
            $courses[$number] = $course;
            $lessons[$number] = $lesson;
            $previous = $course;
        }

        return [$courses, $lessons];
    }

    private function banner(string $url): Crawler
    {
        return (new Crawler($this->get($url)->assertOk()->getContent()))->filter('[data-testid="course-continuation-banner"]');
    }

    #[DataProvider('layouts')]
    public function test_a_three_part_programme_keeps_each_hop_truthful(bool $hybrid): void
    {
        config(['features.cabinet_hybrid' => $hybrid]);
        $student = User::factory()->create();
        [$courses, $lessons] = $this->chain($student, enrolledInPrevious: true);
        $this->actingAs($student);

        $third = $this->banner(route('student.course', $courses[25]->slug));
        $firstLink = $third->filter('[data-testid="continuation-first-lesson"]');
        $courseLink = $third->filter('[data-testid="continuation-predecessor-course"]');
        $this->assertSame(route('student.lesson', [$courses[13]->slug, $lessons[13]->id]), $firstLink->attr('href'));
        $this->assertSame(route('student.course', $courses[13]->slug), $courseLink->attr('href'));
        $this->get($firstLink->attr('href'))->assertOk()->assertSee($lessons[13]->title);
        $this->assertStringContainsString('с 25-го занятия', $third->text());
        $this->assertStringContainsString('Предыдущая часть — в курсе «Учебная часть 13»', $third->text());
        $this->assertStringNotContainsString('Начало (с 1-го)', $third->text());
        $this->assertSame('Открыть первое опубликованное занятие', $firstLink->text());
        $this->assertSame('К предыдущему курсу', $courseLink->text());

        $second = $this->banner($courseLink->attr('href'));
        $beginningLessonLink = $second->filter('[data-testid="continuation-first-lesson"]');
        $beginningCourseLink = $second->filter('[data-testid="continuation-predecessor-course"]');
        $this->assertStringContainsString('с 13-го занятия', $second->text());
        $this->assertStringContainsString('Начало (с 1-го) — в курсе «Учебная часть 1»', $second->text());
        $this->assertSame('Открыть 1-е занятие', $beginningLessonLink->text());
        $this->assertSame('К курсу с началом', $beginningCourseLink->text());
        $this->assertSame(route('student.lesson', [$courses[1]->slug, $lessons[1]->id]), $beginningLessonLink->attr('href'));
        $this->assertSame(route('student.course', $courses[1]->slug), $beginningCourseLink->attr('href'));
        $this->get($beginningLessonLink->attr('href'))->assertOk()->assertSee($lessons[1]->title);
        $this->get($beginningCourseLink->attr('href'))->assertOk()->assertDontSee('data-testid="course-continuation-banner"', false);
    }

    public function test_an_unenrolled_previous_part_still_points_to_its_public_course_page(): void
    {
        config(['features.cabinet_hybrid' => false]);
        $student = User::factory()->create();
        [$courses] = $this->chain($student, enrolledInPrevious: false);
        $this->actingAs($student);

        $banner = $this->banner(route('student.course', $courses[25]->slug));
        $this->assertCount(0, $banner->filter('[data-testid="continuation-first-lesson"]'));
        $link = $banner->filter('[data-testid="continuation-predecessor-course"]');
        $this->assertSame(route('shop.course.show', $courses[13]->slug), $link->attr('href'));
        $this->get($link->attr('href'))->assertOk()->assertSee($courses[13]->title);
        $this->assertSame('Страница предыдущего курса', $link->text());
        $this->assertStringContainsString('к записям предыдущей части', $banner->text());
        $this->assertStringNotContainsString('Начало (с 1-го)', $banner->text());
    }
}
