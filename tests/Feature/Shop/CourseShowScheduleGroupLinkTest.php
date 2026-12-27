<?php

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\Tariff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CourseShowScheduleGroupLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_paid_student_does_not_see_another_groups_join_link(): void
    {
        [$course, $groupA, $groupB] = $this->courseWithTwoGroups();

        Schedule::create([
            'title' => 'Занятие потока A',
            'start' => now()->addDay(),
            'link' => 'https://zoom.example.test/j/stream-a-join',
            'course_id' => $course->id,
            'group_id' => $groupA->id,
        ]);
        Schedule::create([
            'title' => 'Занятие потока B',
            'start' => now()->addDays(2),
            'link' => 'https://zoom.example.test/j/stream-b-join',
            'zoom_start_url' => 'https://zoom.example.test/s/host-start',
            'course_id' => $course->id,
            'group_id' => $groupB->id,
        ]);

        $buyer = User::factory()->create();
        Payment::create([
            'user_id' => $buyer->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'status' => 'paid',
            'tariff' => 'full',
        ]);
        // Оплата записывает во все группы курса. Снятие с потока B оставляет оплату.
        $buyer->groups()->detach($groupB->id);

        $this->actingAs($buyer)
            ->get('/k/'.$course->slug)
            ->assertOk()
            ->assertSee('https://zoom.example.test/j/stream-a-join', false)
            ->assertDontSee('https://zoom.example.test/j/stream-b-join', false)
            ->assertDontSee('https://zoom.example.test/s/host-start', false);
    }

    public function test_paid_member_of_the_session_group_still_sees_the_join_link(): void
    {
        [$course, , $groupB] = $this->courseWithTwoGroups();

        Schedule::create([
            'title' => 'Занятие потока B',
            'start' => now()->addDay(),
            'link' => 'https://zoom.example.test/j/stream-b-join',
            'course_id' => $course->id,
            'group_id' => $groupB->id,
        ]);

        $buyer = User::factory()->create();
        Payment::create([
            'user_id' => $buyer->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'status' => 'paid',
            'tariff' => 'full',
        ]);

        $this->actingAs($buyer)
            ->get('/k/'.$course->slug)
            ->assertOk()
            ->assertSee('https://zoom.example.test/j/stream-b-join', false);
    }

    public function test_guest_and_unpaid_group_member_do_not_see_the_join_link(): void
    {
        [$course, $groupA] = $this->courseWithTwoGroups();

        Schedule::create([
            'title' => 'Занятие потока A',
            'start' => now()->addDay(),
            'link' => 'https://zoom.example.test/j/stream-a-join',
            'course_id' => $course->id,
            'group_id' => $groupA->id,
        ]);

        $this->get('/k/'.$course->slug)
            ->assertOk()
            ->assertDontSee('https://zoom.example.test/j/stream-a-join', false);

        $member = User::factory()->create();
        $member->groups()->attach($groupA->id);

        $this->actingAs($member)
            ->get('/k/'.$course->slug)
            ->assertOk()
            ->assertDontSee('https://zoom.example.test/j/stream-a-join', false);
    }

    /**
     * @return array{0: Course, 1: Group, 2: Group}
     */
    private function courseWithTwoGroups(): array
    {
        $course = Course::factory()->create([
            'slug' => 'shop-group-link-course',
            'is_active' => true,
            'is_visible' => true,
        ]);
        $groupA = Group::create(['name' => 'Поток A']);
        $groupB = Group::create(['name' => 'Поток B']);
        $course->groups()->attach([$groupA->id, $groupB->id]);
        Tariff::factory()->for($course)->create(['is_active' => true]);

        return [$course, $groupA, $groupB];
    }
}
