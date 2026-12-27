<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\SupportAnswerSuggestion;
use App\Models\User;
use App\Services\Bot\StudentSelfService;
use App\Services\Support\SupportAnswerFactResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupportFactAccessGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_unpaid_student_does_not_receive_a_paid_recording_url(): void
    {
        [$course, $group, $student] = $this->courseGroupStudent(true);
        $lesson = Lesson::factory()->for($course)->create([
            'group_id' => $group->id,
            'title' => 'Платный урок',
            'is_published' => true,
            'is_free' => false,
            'block_number' => 1,
            'youtube_url' => 'https://youtu.be/paid-secret',
            'lesson_date' => now()->subDay(),
        ]);

        $recording = app(SupportAnswerFactResolver::class)->resolve(
            SupportAnswerSuggestion::CATEGORY_RECORDING,
            $student,
        );
        $reply = app(StudentSelfService::class)->lmsFactReply($student, 'где запись урока');
        $gate = $this->actingAs($student)->get('/c/'.$course->slug.'/u/'.$lesson->id.'/video/youtube');

        $gate->assertNotFound();
        $this->assertNull($recording);
        $this->assertNull($reply);
    }

    public function test_archived_course_does_not_return_the_zoom_link(): void
    {
        [$course, $group, $student] = $this->courseGroupStudent(false);
        $schedule = Schedule::create([
            'title' => 'Архивное занятие',
            'start' => now()->addDay(),
            'end' => now()->addDay()->addHour(),
            'group_id' => $group->id,
            'course_id' => $course->id,
            'link' => 'https://zoom.us/j/archived-secret',
        ]);
        Lesson::factory()->for($course)->create([
            'group_id' => $group->id,
            'title' => 'Архивная запись',
            'is_published' => true,
            'youtube_url' => 'https://youtu.be/archived-secret',
            'lesson_date' => now()->subDay(),
        ]);

        $zoom = app(SupportAnswerFactResolver::class)->resolve(SupportAnswerSuggestion::CATEGORY_ZOOM, $student);
        $recording = app(SupportAnswerFactResolver::class)->resolve(SupportAnswerSuggestion::CATEGORY_RECORDING, $student);
        $reply = app(StudentSelfService::class)->lmsFactReply($student, 'пришлите ссылку на zoom');
        $join = $this->actingAs($student)->get('/class/'.$schedule->id.'/join');

        $join->assertForbidden();
        $this->assertNull($zoom);
        $this->assertNull($recording);
        $this->assertNull($reply);
    }

    public function test_hidden_preview_recording_is_not_handed_out_when_the_player_refuses_it(): void
    {
        $course = Course::factory()->create([
            'is_active' => true,
            'is_visible' => false,
            'slug' => 'hidden-preview-support',
        ]);
        $group = Group::create(['name' => 'Скрытый поток']);
        $course->groups()->attach($group->id);
        $student = User::factory()->create();
        $this->pay($student, $course);
        $student->groups()->sync([$group->id]);
        $lesson = Lesson::factory()->for($course)->create([
            'group_id' => $group->id,
            'title' => 'Скрытый пример',
            'is_published' => true,
            'is_free' => false,
            'is_preview' => true,
            'block_number' => 1,
            'youtube_url' => 'https://youtu.be/hidden-preview',
            'lesson_date' => now()->subDay(),
        ]);

        $gate = $this->actingAs($student)->get('/c/'.$course->slug.'/u/'.$lesson->id.'/video/youtube');
        $reply = app(StudentSelfService::class)->lmsFactReply($student->fresh(), 'где запись урока');

        $gate->assertNotFound();
        $this->assertTrue($reply === null || ! str_contains($reply, 'hidden-preview'));
        $this->assertTrue($reply === null || ! str_contains($reply, '/video/'));
    }

    public function test_enforced_recording_gate_is_not_bypassed_by_the_support_reply(): void
    {
        config()->set('features.membership_recording_enforce', true);
        [$course, $group, $student] = $this->courseGroupStudent(true);
        $this->pay($student, $course);
        $lesson = Lesson::factory()->for($course)->create([
            'group_id' => $group->id,
            'title' => 'Запись без клуба',
            'is_published' => true,
            'is_free' => false,
            'block_number' => 1,
            'youtube_url' => 'https://youtu.be/club-secret',
            'lesson_date' => now()->subDay(),
        ]);

        $gate = $this->actingAs($student->fresh())->get('/c/'.$course->slug.'/u/'.$lesson->id.'/video/youtube');
        $reply = app(StudentSelfService::class)->lmsFactReply($student->fresh(), 'где запись урока');

        $gate->assertNotFound();
        $this->assertNull($reply);
    }

    public function test_paid_student_still_receives_their_zoom_link_and_recording(): void
    {
        [$course, $group, $student] = $this->courseGroupStudent(true);
        $this->pay($student, $course);
        Schedule::create([
            'title' => 'Своё занятие',
            'start' => now()->addDay(),
            'end' => now()->addDay()->addHour(),
            'group_id' => $group->id,
            'course_id' => $course->id,
            'link' => 'https://zoom.us/j/own-secret',
        ]);
        Lesson::factory()->for($course)->create([
            'group_id' => $group->id,
            'title' => 'Своя запись',
            'is_published' => true,
            'is_free' => false,
            'block_number' => 1,
            'youtube_url' => 'https://youtu.be/own-secret',
            'lesson_date' => now()->subDay(),
        ]);

        $zoom = app(StudentSelfService::class)->lmsFactReply($student, 'пришлите ссылку на zoom');
        $recording = app(StudentSelfService::class)->lmsFactReply($student, 'где запись урока');

        $this->assertNotNull($zoom);
        $this->assertStringContainsString('/class/', $zoom);
        $this->assertStringNotContainsString('https://zoom.us/j/own-secret', $zoom);
        $this->assertNotNull($recording);
        $this->assertStringContainsString('/video/youtube', $recording);
        $this->assertStringNotContainsString('https://youtu.be/own-secret', $recording);
    }

    /**
     * @return array{0: Course, 1: Group, 2: User}
     */
    private function courseGroupStudent(bool $active): array
    {
        $course = Course::factory()->create(['is_active' => $active]);
        $group = Group::create(['name' => 'Поток '.$course->id]);
        $course->groups()->attach($group->id);
        $student = User::factory()->create();
        $student->groups()->attach($group->id);

        return [$course, $group, $student];
    }

    private function pay(User $student, Course $course): void
    {
        Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 4800,
            'status' => 'paid',
            'is_conditional' => false,
            'start_block' => 1,
            'end_block' => 1,
            'tariff' => 'full',
        ]);
    }
}
