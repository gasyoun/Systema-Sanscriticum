<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Services\LessonPackRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LessonPackMalformedQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_malformed_profile_queries_fail_closed_before_pack_loading(): void
    {
        Http::preventStrayRequests();
        config([
            'lyw.enabled' => true,
            'lyw.levels' => ['base', 'nol', 'prodolzhayushchiy'],
            'lyw.interests' => ['base', 'yoga'],
            'lyw.default_level' => 'base',
            'lyw.default_interest' => 'base',
            'lyw.enabled_groups' => ['base' => true, 'nol-yoga' => true],
        ]);

        $course = Course::factory()->create(['title' => 'Fixture course', 'is_active' => true]);
        $lesson = Lesson::factory()->free()->create(['course_id' => $course->id]);
        $user = User::factory()->create();
        $url = route('student.lesson.lessonpack', [$course->slug, $lesson->id]);

        $this->mock(LessonPackRepository::class, function ($mock): void {
            $mock->shouldNotReceive('load');
        });

        $this->actingAs($user);
        foreach ([
            '?level%5B%5D=nol&interest=yoga',
            '?level=nol&interest%5B%5D=yoga',
            '?level%5Bfoo%5D=nol&interest%5B%5D=yoga',
            '?level=prodolzhayushchiy&interest%5B%5D=yoga',
        ] as $query) {
            $this->get($url.$query)->assertBadRequest();
        }

        // Valid but unapproved group remains forbidden by the original flag.
        $this->get($url.'?level=prodolzhayushchiy&interest=yoga')->assertNotFound();
        config(['lyw.enabled' => false]);
        $this->get($url.'?level%5B%5D=nol')->assertNotFound();
    }

    public function test_valid_and_invalid_scalar_profiles_keep_existing_resolution(): void
    {
        Http::preventStrayRequests();
        $this->withoutVite();
        config([
            'lyw.enabled' => true,
            'lyw.default_zan' => 1,
            'lyw.levels' => ['base', 'nol'],
            'lyw.interests' => ['base', 'yoga'],
            'lyw.default_level' => 'base',
            'lyw.default_interest' => 'base',
            'lyw.enabled_groups' => ['base' => true, 'nol-yoga' => true],
        ]);

        $course = Course::factory()->create(['title' => 'Fixture course', 'is_active' => true]);
        $lesson = Lesson::factory()->free()->create(['course_id' => $course->id]);
        $user = User::factory()->create();
        $url = route('student.lesson.lessonpack', [$course->slug, $lesson->id]);

        $pack = ['manifest' => [], 'text' => 'Fixture lesson', 'mindmap' => 'graph TD', 'dir' => 'fixture-only'];
        $this->mock(LessonPackRepository::class, function ($mock) use ($pack): void {
            $mock->shouldReceive('load')->once()->with(1, 'nol', 'yoga')->andReturn($pack);
            $mock->shouldReceive('load')->twice()->with(1, 'base', 'base')->andReturn($pack);
        });

        $this->actingAs($user)->get($url.'?level=nol&interest=yoga')
            ->assertOk()->assertViewHas('profileLevel', 'nol')->assertViewHas('profileInterest', 'yoga');
        $this->get($url)->assertOk()->assertViewHas('profileLevel', 'base')->assertViewHas('profileInterest', 'base');
        $this->get($url.'?level=unknown&interest=unknown')
            ->assertOk()->assertViewHas('profileLevel', 'base')->assertViewHas('profileInterest', 'base');
    }
}
