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

class InactiveCourseShopJoinTest extends TestCase
{
    use RefreshDatabase;

    public function test_paid_student_does_not_see_join_link_after_course_is_archived(): void
    {
        [$course, $buyer, $schedule] = $this->paidBuyerWithUpcomingClass();

        $this->actingAs($buyer)
            ->get('/k/'.$course->slug)
            ->assertOk()
            ->assertSee('https://zoom.example.test/j/archived-shop-secret', false);

        $course->update(['is_active' => false]);

        $this->actingAs($buyer)->get('/c/'.$course->slug)->assertNotFound();

        $this->actingAs($buyer)
            ->get('/k/'.$course->slug)
            ->assertOk()
            ->assertDontSee('https://zoom.example.test/j/archived-shop-secret', false)
            ->assertDontSee('https://zoom.example.test/s/archived-shop-host', false)
            ->assertDontSee('Подключиться');

        $this->assertSame('https://zoom.example.test/j/archived-shop-secret', $schedule->fresh()->link);
    }

    public function test_guest_still_does_not_see_the_join_link_on_an_archived_course(): void
    {
        [$course] = $this->paidBuyerWithUpcomingClass();
        $course->update(['is_active' => false]);

        $this->get('/k/'.$course->slug)
            ->assertOk()
            ->assertDontSee('https://zoom.example.test/j/archived-shop-secret', false);
    }

    /**
     * @return array{0: Course, 1: User, 2: Schedule}
     */
    private function paidBuyerWithUpcomingClass(): array
    {
        $course = Course::factory()->create([
            'slug' => 'archived-shop-join-course',
            'is_active' => true,
            'is_visible' => true,
        ]);
        $group = Group::create(['name' => 'Поток']);
        $course->groups()->attach($group);
        Tariff::factory()->for($course)->create(['is_active' => true]);
        $schedule = Schedule::create([
            'title' => 'Занятие с ссылкой',
            'course_id' => $course->id,
            'group_id' => $group->id,
            'start' => now()->addDay(),
            'link' => 'https://zoom.example.test/j/archived-shop-secret',
            'zoom_start_url' => 'https://zoom.example.test/s/archived-shop-host',
        ]);

        $buyer = User::factory()->create();
        Payment::create([
            'user_id' => $buyer->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'status' => 'paid',
            'tariff' => 'full',
        ]);

        return [$course, $buyer, $schedule];
    }
}
