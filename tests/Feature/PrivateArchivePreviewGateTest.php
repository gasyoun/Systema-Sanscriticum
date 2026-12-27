<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrivateArchivePreviewGateTest extends TestCase
{
    use RefreshDatabase;

    private function offerCourse(): Course
    {
        $slug = (string) config('membership.private_archives.archives.yoga_sutras.offer_course_slug');

        return Course::factory()->create([
            'slug' => $slug,
            'title' => 'Закрытый архив',
            'is_visible' => true,
            'is_active' => true,
        ]);
    }

    private function previewLesson(Course $course): Lesson
    {
        return Lesson::factory()->for($course)->create([
            'title' => 'Закрытый пробный урок',
            'is_preview' => true,
            'is_published' => true,
            'is_free' => false,
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
        ]);
    }

    public function test_closed_private_archive_hides_preview_page_and_guest_video(): void
    {
        config()->set('features.membership_private_archives', true);
        $course = $this->offerCourse();
        $lesson = $this->previewLesson($course);

        $this->get(route('shop.course.show', $course->slug))->assertNotFound();
        $this->get(route('shop.course.preview', $course->slug))->assertNotFound();
        $this->get(route('student.recording.gate', [$course->slug, $lesson->id, 'youtube']))
            ->assertNotFound();
    }

    public function test_private_archive_preview_stays_public_while_the_flag_is_off(): void
    {
        config()->set('features.membership_private_archives', false);
        $course = $this->offerCourse();
        $lesson = $this->previewLesson($course);

        $this->get(route('shop.course.preview', $course->slug))
            ->assertOk()
            ->assertSee('Закрытый пробный урок');
        $this->get(route('student.recording.gate', [$course->slug, $lesson->id, 'youtube']))
            ->assertRedirect('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?enablejsapi=1&rel=0');
    }

    public function test_buyer_can_still_open_a_closed_archive_preview_recording(): void
    {
        config()->set('features.membership_private_archives', true);
        config()->set('features.membership_recording_enforce', false);

        $course = $this->offerCourse();
        $group = Group::create(['name' => 'Архив '.$course->id]);
        $course->groups()->attach($group->id);
        $lesson = $this->previewLesson($course);
        $lesson->update(['group_id' => $group->id, 'block_number' => 1]);

        $buyer = User::factory()->create();
        $buyer->groups()->attach($group->id);
        Payment::create([
            'user_id' => $buyer->id,
            'course_id' => $course->id,
            'amount' => 6000,
            'tariff' => 'full',
            'status' => 'paid',
        ]);

        $this->actingAs($buyer)
            ->get(route('student.recording.gate', [$course->slug, $lesson->id, 'youtube']))
            ->assertRedirect('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?enablejsapi=1&rel=0');
    }
}
