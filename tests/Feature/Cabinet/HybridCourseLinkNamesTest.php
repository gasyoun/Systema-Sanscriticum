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
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class HybridCourseLinkNamesTest extends TestCase
{
    use RefreshDatabase;

    public function test_course_buttons_identify_their_distinct_courses(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['features.cabinet_hybrid' => true]);
        $user = User::factory()->create();
        $group = Group::create(['name' => 'Тестовая группа']);
        $user->groups()->attach($group);
        $courses = collect(['Грамматика тест А', 'Грамматика тест Б'])->map(function ($title) use ($group) {
            $course = Course::factory()->create(['is_active' => true, 'title' => $title]);
            $course->groups()->attach($group);
            Lesson::factory()->create(['course_id' => $course->id, 'group_id' => $group->id, 'is_free' => true]);

            return $course;
        });

        $response = $this->actingAs($user)->get(route('student.dashboard'))->assertOk();
        $page = new Crawler($response->getContent());
        foreach ($courses as $course) {
            $link = $page->filter('article a[aria-label]')->reduce(fn ($node) => $node->attr('aria-label') === 'Открыть курс: '.$course->title);
            $this->assertCount(1, $link);
            $this->assertSame(route('student.course', $course->slug), $link->attr('href'));
            $this->assertSame('Открыть курс', $link->text());
        }
    }
}
