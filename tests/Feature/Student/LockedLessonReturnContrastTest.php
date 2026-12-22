<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class LockedLessonReturnContrastTest extends TestCase
{
    use RefreshDatabase;

    public function test_locked_lesson_keeps_readable_number_and_return_link(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['mini_courses.slug' => 'locked-contrast-fixture', 'mini_courses.drip_days' => 3, 'mini_courses.grammar_course_id' => 0, 'mini_courses.trial_course_id' => 0]);
        $student = User::factory()->create(['email' => 'fixture@example.test']);
        $group = Group::create(['name' => 'Учебная группа']);
        $student->groups()->attach($group);
        $course = Course::factory()->create(['is_active' => true, 'slug' => 'locked-contrast-fixture']);
        $course->groups()->attach($group);
        Lesson::factory()->create(['course_id' => $course->id, 'title' => 'Урок 1', 'is_free' => true]);
        $lesson = Lesson::factory()->create(['course_id' => $course->id, 'title' => 'Урок 2', 'is_free' => true]);
        DB::table('course_user')->insert(['user_id' => $student->id, 'course_id' => $course->id, 'created_at' => now(), 'updated_at' => now()]);
        $response = $this->actingAs($student)->get(route('student.lesson', [$course->slug, $lesson->id]))->assertOk()
            ->assertSee('Урок 2')->assertSee('откроется')->assertDontSee('Завершить и продолжить');
        $page = new Crawler($response->getContent());
        $return = $page->filterXPath('//a[normalize-space(.)="К списку уроков"]');
        $this->assertSame(route('student.course', $course->slug), $return->attr('href'));
        $this->assertContains('bg-[#A94D1F]', explode(' ', $return->attr('class')));
        $this->assertContains('hover:bg-[#8B3E19]', explode(' ', $return->attr('class')));
        $this->assertCount(1, $page->filterXPath('//p[contains(@class,"text-[#A94D1F]")]'));
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
