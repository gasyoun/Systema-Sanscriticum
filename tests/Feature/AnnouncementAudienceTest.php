<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendMessengerAlerts;
use App\Models\Announcement;
use App\Models\Course;
use App\Models\Group;
use App\Models\User;
use App\Services\AnnouncementDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class AnnouncementAudienceTest extends TestCase
{
    use RefreshDatabase;

    public function test_course_targeted_announcement_stays_inside_that_course(): void
    {
        [$insider, $outsider, $course] = $this->coursePair();

        Announcement::query()->create([
            'title' => 'Secret Course Announcement Probe',
            'preview' => 'Secret preview probe',
            'content' => 'Secret body probe',
            'is_published' => true,
            'target_courses' => [$course->id],
        ]);

        $this->actingAs($outsider)
            ->get(route('student.messages'))
            ->assertOk()
            ->assertDontSee('Secret Course Announcement Probe');

        $this->actingAs($insider)
            ->get(route('student.messages'))
            ->assertOk()
            ->assertSee('Secret Course Announcement Probe');
    }

    public function test_untargeted_announcement_stays_visible_to_every_student(): void
    {
        $student = User::factory()->create();

        Announcement::query()->create([
            'title' => 'Open Announcement Probe',
            'preview' => 'Open preview',
            'content' => 'Open body',
            'is_published' => true,
        ]);

        $this->actingAs($student)
            ->get(route('student.messages'))
            ->assertOk()
            ->assertSee('Open Announcement Probe');
    }

    public function test_legacy_group_target_still_hides_the_announcement(): void
    {
        $group = Group::factory()->create();
        $insider = User::factory()->create();
        $insider->groups()->attach($group->id);
        $outsider = User::factory()->create();

        Announcement::query()->create([
            'title' => 'Legacy Group Announcement Probe',
            'preview' => 'Legacy preview',
            'content' => 'Legacy body',
            'is_published' => true,
            'target_groups' => [$group->id],
        ]);

        $this->actingAs($outsider)
            ->get(route('student.messages'))
            ->assertOk()
            ->assertDontSee('Legacy Group Announcement Probe');

        $this->actingAs($insider)
            ->get(route('student.messages'))
            ->assertOk()
            ->assertSee('Legacy Group Announcement Probe');
    }

    public function test_course_targeted_dispatch_reaches_only_that_course(): void
    {
        Bus::fake();
        [$insider, $outsider, $course] = $this->coursePair();
        $insider->forceFill(['wants_messenger_announcements' => true])->save();
        $outsider->forceFill(['wants_messenger_announcements' => true])->save();

        $announcement = Announcement::query()->create([
            'title' => 'Course Dispatch Probe',
            'preview' => 'Dispatch preview',
            'content' => 'Dispatch body',
            'is_published' => true,
            'send_to_telegram' => true,
            'target_courses' => [$course->id],
        ]);

        app(AnnouncementDispatcher::class)->dispatch($announcement);

        Bus::assertDispatched(SendMessengerAlerts::class, function (SendMessengerAlerts $job) use ($insider): bool {
            return (int) $job->user->id === (int) $insider->id;
        });
        Bus::assertDispatchedTimes(SendMessengerAlerts::class, 1);
    }

    /**
     * @return array{0: User, 1: User, 2: Course}
     */
    private function coursePair(): array
    {
        $course = Course::factory()->create(['is_active' => true]);
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);

        $insider = User::factory()->create();
        $insider->groups()->attach($group->id);

        return [$insider, User::factory()->create(), $course];
    }
}
