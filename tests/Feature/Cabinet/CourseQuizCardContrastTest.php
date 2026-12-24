<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\Course;
use App\Models\CourseQuiz;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class CourseQuizCardContrastTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_cabinet_course_pages_use_readable_quiz_card_text(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $user = User::factory()->create();
        $group = Group::create(['name' => 'Учебная группа']);
        $user->groups()->attach($group);
        $course = Course::factory()->create(['is_active' => true, 'is_visible' => true]);
        $course->groups()->attach($group);
        CourseQuiz::create(['course_id' => $course->id, 'block_number' => 1, 'title' => 'Учебный квиз', 'is_active' => true]);

        foreach ([false, true] as $hybrid) {
            config(['features.cabinet_hybrid' => $hybrid]);
            $response = $this->actingAs($user)->get(route('student.course', $course->slug))->assertOk();
            $page = new Crawler($response->getContent());
            $card = $page->filter('section[aria-label="Квизы этапов курса"] a');
            $this->assertCount(1, $card);
            $this->assertSame(route('student.course.quiz', [$course->slug, 1]), $card->attr('href'));
            $label = $card->filterXPath('.//span[normalize-space(.)="Этап 1"]');
            $title = $card->filterXPath('.//span[normalize-space(.)="Учебный квиз"]');
            $this->assertContains('text-[#A94D1F]', explode(' ', $label->attr('class')));
            $this->assertContains('group-hover:text-[#A94D1F]', explode(' ', $title->attr('class')));
        }
    }
}
