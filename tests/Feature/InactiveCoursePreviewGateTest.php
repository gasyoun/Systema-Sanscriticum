<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InactiveCoursePreviewGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_open_preview_of_an_inactive_visible_course(): void
    {
        $course = Course::factory()->create([
            'is_visible' => true,
            'is_active' => false,
        ]);
        $lesson = Lesson::factory()->for($course)->create([
            'title' => 'Inactive Direct Preview',
            'is_preview' => true,
            'is_published' => true,
            'video_url' => 'https://cdn.example.test/secret-inactive-preview.mp4',
        ]);

        $this->get(route('shop.course.preview', $course->slug))
            ->assertNotFound()
            ->assertDontSee('secret-inactive-preview.mp4', false);

        $this->get(route('student.recording.gate', [$course->slug, $lesson->id, 'video']))
            ->assertNotFound();
    }

    public function test_student_cannot_open_preview_of_an_inactive_visible_course(): void
    {
        $course = Course::factory()->create([
            'is_visible' => true,
            'is_active' => false,
        ]);
        Lesson::factory()->for($course)->create([
            'is_preview' => true,
            'is_published' => true,
            'video_url' => 'https://cdn.example.test/secret-inactive-preview.mp4',
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('shop.course.preview', $course->slug))
            ->assertNotFound();
    }

    public function test_admin_can_still_open_preview_of_an_inactive_course(): void
    {
        $course = Course::factory()->create([
            'is_visible' => true,
            'is_active' => false,
        ]);
        Lesson::factory()->for($course)->create([
            'title' => 'Admin Inactive Preview',
            'is_preview' => true,
            'is_published' => true,
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
        ]);

        $admin = User::factory()->create([
            'role' => 'admin',
            'is_admin' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('shop.course.preview', $course->slug))
            ->assertOk()
            ->assertSee('Admin Inactive Preview');
    }

    public function test_active_course_preview_still_opens_for_a_guest(): void
    {
        $course = Course::factory()->create([
            'is_visible' => true,
            'is_active' => true,
        ]);
        Lesson::factory()->for($course)->create([
            'title' => 'Active Direct Preview',
            'is_preview' => true,
            'is_published' => true,
            'video_url' => 'https://cdn.example.test/public-active-preview.mp4',
        ]);

        $this->get(route('shop.course.preview', $course->slug))
            ->assertOk()
            ->assertSee('public-active-preview.mp4', false);
    }
}
