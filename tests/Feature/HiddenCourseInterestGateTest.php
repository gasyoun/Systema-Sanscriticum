<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseInterestRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class HiddenCourseInterestGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        RateLimiter::clear('course-interest:127.0.0.1');
        config(['features.course_interest_form' => true]);
    }

    public function test_hidden_course_interest_form_embed_and_store_return_404(): void
    {
        $course = Course::factory()->create([
            'title' => 'Hidden Interest Gate Course',
            'slug' => 'hidden-interest-gate',
            'is_visible' => false,
            'revive_threshold' => 7,
        ]);

        $this->get('/interest/'.$course->slug)
            ->assertNotFound()
            ->assertDontSee('Hidden Interest Gate Course', false);

        $this->get('/interest/'.$course->slug.'/embed')
            ->assertNotFound()
            ->assertDontSee('Hidden Interest Gate Course', false);

        $this->post('/interest/'.$course->slug, [
            'intent' => CourseInterestRequest::INTENT_JOIN,
            'email' => 'hidden-interest@example.test',
            'website' => '',
            'ff_ts' => encrypt((string) (now()->timestamp - 5)),
            'pd_consent' => '1',
        ])->assertNotFound();

        $this->assertSame(0, CourseInterestRequest::query()->count());
    }

    public function test_visible_course_interest_form_still_opens(): void
    {
        Course::factory()->create([
            'title' => 'Visible Interest Gate Course',
            'slug' => 'visible-interest-gate',
            'is_visible' => true,
        ]);

        $this->get('/interest/visible-interest-gate')
            ->assertOk()
            ->assertSee('Visible Interest Gate Course');
    }

    public function test_announcement_slug_without_a_course_card_still_opens(): void
    {
        $this->get('/interest/kosmografiya')
            ->assertOk()
            ->assertSee('Kosmografiya');
    }

    public function test_private_archive_interest_form_returns_404_when_archives_are_closed(): void
    {
        config(['features.membership_private_archives' => true]);

        Course::factory()->create([
            'title' => 'Private Archive Interest Course',
            'slug' => 'ioga-sutry-patandzali-1-potok-2025',
            'is_visible' => true,
        ]);

        $this->get('/interest/ioga-sutry-patandzali-1-potok-2025')
            ->assertNotFound()
            ->assertDontSee('Private Archive Interest Course', false);
    }
}
