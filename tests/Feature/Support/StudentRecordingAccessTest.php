<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\LessonAccessGrant;
use App\Models\Payment;
use App\Models\User;
use App\Services\Access\StudentRecordingAccess;
use App\Support\BuhlerLessonPages;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentRecordingAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_recording_access_follows_the_player_refusals_and_grants(): void
    {
        $access = app(StudentRecordingAccess::class);

        $orphan = new Lesson(['youtube_url' => 'https://youtu.be/orphanvid01']);
        $orphan->setRelation('course', null);
        $this->assertFalse($access->allows(null, $orphan));

        [$course, $group, $student] = $this->enrolledStudent();
        $silent = $this->lesson($course, $group, ['youtube_url' => null, 'rutube_url' => null, 'video_url' => null]);
        $this->assertFalse($access->allows($student, $silent));

        $draft = $this->lesson($course, $group, ['is_published' => false]);
        $this->assertFalse($access->allows($student, $draft));

        $rutube = $this->lesson($course, $group, [
            'youtube_url' => null,
            'rutube_url' => 'https://rutube.ru/video/abc',
        ]);
        $video = $this->lesson($course, $group, [
            'youtube_url' => null,
            'video_url' => 'https://cdn.example.test/lesson.mp4',
        ]);
        $this->pay($student, $course);
        $this->assertTrue($access->allows($student->fresh(), $rutube));
        $this->assertTrue($access->allows($student->fresh(), $video));

        $free = $this->lesson($course, $group, ['is_free' => true, 'youtube_url' => 'https://youtu.be/freelesson1']);
        $this->assertTrue($access->allows(null, $free));

        $paid = $this->lesson($course, $group, ['youtube_url' => 'https://youtu.be/paidlesson1']);
        $this->assertFalse($access->allows(null, $paid));

        $stranger = User::factory()->create();
        $this->assertFalse($access->allows($stranger, $paid));

        $course->update(['is_active' => false]);
        $this->assertFalse($access->allows($student->fresh(), $paid->fresh()));

        $admin = User::factory()->create(['role' => Roles::ADMIN]);
        // Без флага архива админ проходит проверку is_active, а решение о записи
        // всё равно считает покупку. Флаг открывает запись персоналу.
        $this->assertFalse($access->allows($admin, $paid->fresh()));

        config(['features.staff_archive_access' => true]);
        $this->assertTrue($access->allows($admin, $paid->fresh()));
        config(['features.staff_archive_access' => false]);

        $course->update(['is_active' => true, 'is_visible' => false]);
        $preview = $this->lesson($course, $group, [
            'is_preview' => true,
            'is_free' => false,
            'youtube_url' => 'https://youtu.be/previewvid1',
        ]);
        $this->assertFalse($access->allows($student->fresh(), $preview));
        config(['features.staff_archive_access' => true]);
        $this->assertTrue($access->allows($admin, $preview));
        config(['features.staff_archive_access' => false]);

        $course->update(['is_visible' => true]);
        $this->assertTrue($access->allows(null, $preview->fresh()));

        $granted = User::factory()->create();
        LessonAccessGrant::query()->create([
            'user_id' => $granted->id,
            'lesson_id' => $paid->id,
            'course_id' => $course->id,
            'reason' => 'support-fact',
            'granted_at' => now(),
        ]);
        $this->assertTrue($access->allows($granted, $paid->fresh()));

        $buhler = Course::factory()->create([
            'slug' => BuhlerLessonPages::COURSE_SLUG,
            'is_active' => true,
            'is_visible' => true,
        ]);
        $buhlerGroup = Group::create(['name' => 'Бюлер '.$buhler->id]);
        $buhler->groups()->attach($buhlerGroup->id);
        $membersOnly = $this->lesson($buhler, $buhlerGroup, [
            'title' => 'Урок XXX — Инфинитив и причастие долженствования',
            'youtube_url' => 'https://youtu.be/buhlermemb1',
        ]);
        $this->assertFalse($access->allows($student->fresh(), $membersOnly));
        config(['features.staff_archive_access' => true]);
        $this->assertTrue($access->allows($admin, $membersOnly));
        config(['features.staff_archive_access' => false]);

        config(['features.membership_private_archives' => true]);
        $private = Course::factory()->create([
            'slug' => 'ioga-sutry-patandzali-1-potok-2025',
            'is_active' => true,
            'is_visible' => true,
        ]);
        $privateGroup = Group::create(['name' => 'Архив '.$private->id]);
        $private->groups()->attach($privateGroup->id);
        $privateFree = $this->lesson($private, $privateGroup, [
            'is_free' => true,
            'youtube_url' => 'https://youtu.be/privatefree1',
        ]);
        $this->assertFalse($access->allows(null, $privateFree));
        $this->assertTrue($access->allows($admin, $privateFree));
    }

    /**
     * @return array{0: Course, 1: Group, 2: User}
     */
    private function enrolledStudent(): array
    {
        $course = Course::factory()->create(['is_active' => true, 'is_visible' => true]);
        $group = Group::create(['name' => 'Поток '.$course->id]);
        $course->groups()->attach($group->id);
        $student = User::factory()->create();
        $student->groups()->attach($group->id);

        return [$course, $group, $student];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function lesson(Course $course, Group $group, array $overrides = []): Lesson
    {
        return Lesson::factory()->for($course)->create(array_merge([
            'group_id' => $group->id,
            'title' => 'Урок '.$course->id.'-'.Lesson::query()->count(),
            'is_published' => true,
            'is_free' => false,
            'is_preview' => false,
            'block_number' => 1,
            'youtube_url' => 'https://youtu.be/defaultvid1',
            'lesson_date' => now()->subDay(),
        ], $overrides));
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
