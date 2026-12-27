<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseFavorite;
use App\Models\CourseWaitlistItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HiddenCourseFavoriteGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['features.course_favorites' => true]);
    }

    public function test_hidden_course_cannot_be_favorited_and_its_title_stays_hidden(): void
    {
        $course = Course::factory()->hidden()->create([
            'title' => 'Hidden Favorite Gate Course',
            'slug' => 'hidden-favorite-gate',
        ]);
        $student = User::factory()->create(['role' => 'student']);

        $this->get('/k/'.$course->slug)->assertNotFound();

        $this->actingAs($student)
            ->postJson('/favorites/toggle', ['course_id' => $course->id])
            ->assertNotFound();

        $this->assertSame(0, CourseFavorite::query()->count());

        $this->actingAs($student)
            ->getJson('/favorites')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertDontSee('Hidden Favorite Gate Course', false);

        $this->actingAs($student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('Hidden Favorite Gate Course');
    }

    public function test_private_archive_course_cannot_be_favorited_when_archives_are_closed(): void
    {
        config(['features.membership_private_archives' => true]);

        $course = Course::factory()->create([
            'title' => 'Private Archive Favorite Gate',
            'slug' => 'ioga-sutry-patandzali-1-potok-2025',
            'is_visible' => true,
        ]);
        $student = User::factory()->create(['role' => 'student']);

        $this->get('/k/'.$course->slug)->assertNotFound();

        $this->actingAs($student)
            ->postJson('/favorites/toggle', ['course_id' => $course->id])
            ->assertNotFound();

        $this->assertSame(0, CourseFavorite::query()->count());

        $this->actingAs($student)
            ->getJson('/favorites')
            ->assertOk()
            ->assertDontSee('Private Archive Favorite Gate', false);

        $this->actingAs($student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('Private Archive Favorite Gate');
    }

    public function test_visible_course_and_waitlist_announcement_can_still_be_favorited(): void
    {
        $course = Course::factory()->create([
            'title' => 'Visible Favorite Gate Course',
            'slug' => 'visible-favorite-gate',
            'is_visible' => true,
        ]);
        CourseWaitlistItem::create([
            'slug' => 'kosmografiya',
            'course_title' => 'Космография',
            'teacher_name' => 'Марцис Гасунс',
            'min_payers' => 8,
            'kind' => 'other',
        ]);
        $student = User::factory()->create(['role' => 'student']);

        $this->actingAs($student)
            ->postJson('/favorites/toggle', ['course_id' => $course->id])
            ->assertOk()
            ->assertJson(['ok' => true, 'favorited' => true]);

        $this->actingAs($student)
            ->postJson('/favorites/toggle', ['waitlist_slug' => 'kosmografiya'])
            ->assertOk()
            ->assertJson(['ok' => true, 'favorited' => true]);

        $list = $this->actingAs($student)->getJson('/favorites')->assertOk();
        $titles = collect($list->json('data'))->pluck('title')->all();
        $this->assertContains('Visible Favorite Gate Course', $titles);
        $this->assertContains('Космография', $titles);
    }

    public function test_existing_hidden_favorite_can_still_be_removed(): void
    {
        $course = Course::factory()->hidden()->create([
            'title' => 'Hidden Favorite Removal Course',
            'slug' => 'hidden-favorite-removal',
        ]);
        $student = User::factory()->create(['role' => 'student']);
        CourseFavorite::create(['user_id' => $student->id, 'course_id' => $course->id]);

        $this->actingAs($student)
            ->postJson('/favorites/toggle', ['course_id' => $course->id])
            ->assertOk()
            ->assertJson(['ok' => true, 'favorited' => false]);

        $this->assertSame(0, CourseFavorite::query()->count());
    }
}
