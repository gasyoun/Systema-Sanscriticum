<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Черновик урока не должен открываться студенту или гостю по прямой ссылке:
 * страница, ворота видео, стенограмма и список курса.
 */
class UnpublishedLessonAccessTest extends TestCase
{
    use RefreshDatabase;

    private const YOUTUBE = 'https://youtu.be/dQw4w9WgXcQ';

    private const EMBED = 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?enablejsapi=1&rel=0';

    public function test_guest_cannot_load_unpublished_preview_or_free_video(): void
    {
        $course = Course::factory()->create(['is_visible' => true, 'is_active' => true]);

        $preview = Lesson::factory()->for($course)->create([
            'is_preview' => true,
            'is_published' => false,
            'youtube_url' => self::YOUTUBE,
        ]);
        $free = Lesson::factory()->for($course)->free()->create([
            'is_published' => false,
            'youtube_url' => self::YOUTUBE,
        ]);

        $this->get(route('student.recording.gate', [$course->slug, $preview->id, 'youtube']))
            ->assertNotFound();
        $this->get(route('student.recording.gate', [$course->slug, $free->id, 'youtube']))
            ->assertNotFound();
    }

    public function test_guest_still_loads_published_preview_video(): void
    {
        $course = Course::factory()->create(['is_visible' => true, 'is_active' => true]);
        $preview = Lesson::factory()->for($course)->create([
            'is_preview' => true,
            'is_published' => true,
            'youtube_url' => self::YOUTUBE,
        ]);

        $this->get(route('student.recording.gate', [$course->slug, $preview->id, 'youtube']))
            ->assertRedirect(self::EMBED);
    }

    public function test_guest_cannot_load_preview_video_of_a_hidden_course(): void
    {
        $course = Course::factory()->create(['is_visible' => false, 'is_active' => true]);
        $preview = Lesson::factory()->for($course)->create([
            'is_preview' => true,
            'is_published' => true,
            'youtube_url' => self::YOUTUBE,
        ]);

        $this->get(route('shop.course.preview', $course->slug))->assertNotFound();
        $this->get(route('student.recording.gate', [$course->slug, $preview->id, 'youtube']))
            ->assertNotFound();
    }

    public function test_student_cannot_open_unpublished_free_lesson_or_transcript(): void
    {
        $user = User::factory()->create();
        $course = Course::factory()->create(['is_active' => true]);
        $lesson = Lesson::factory()->for($course)->free()->create([
            'title' => 'Черновик открытого урока',
            'is_published' => false,
            'transcript_file' => 'transcripts/draft.json',
        ]);

        $this->actingAs($user)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertNotFound();

        $this->actingAs($user)
            ->get(route('student.lesson.transcript', [$course->slug, $lesson->id]))
            ->assertNotFound();
    }

    public function test_course_page_hides_unpublished_lesson_from_enrolled_student(): void
    {
        $course = Course::factory()->create(['is_active' => true]);
        $group = Group::create(['name' => 'Поток черновика']);
        $course->groups()->attach($group->id);

        $student = User::factory()->create();
        $student->groups()->attach($group->id);

        Lesson::factory()->for($course)->free()->create([
            'title' => 'Опубликованный урок потока',
            'is_published' => true,
            'group_id' => $group->id,
        ]);
        Lesson::factory()->for($course)->free()->create([
            'title' => 'Черновик урока потока',
            'is_published' => false,
            'group_id' => $group->id,
        ]);

        $this->actingAs($student)
            ->get(route('student.course', $course->slug))
            ->assertOk()
            ->assertSee('Опубликованный урок потока')
            ->assertDontSee('Черновик урока потока');
    }

    public function test_admin_can_open_unpublished_free_lesson(): void
    {
        $admin = User::factory()->create([
            'role' => Roles::ADMIN,
            'is_admin' => true,
        ]);
        $course = Course::factory()->create(['is_active' => true]);
        $lesson = Lesson::factory()->for($course)->free()->create([
            'title' => 'Черновик для админа',
            'is_published' => false,
        ]);

        $this->actingAs($admin)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk()
            ->assertSee('Черновик для админа');
    }

    public function test_partial_lesson_row_still_reads_publication_from_the_database(): void
    {
        $student = User::factory()->create();
        $course = Course::factory()->create(['is_active' => true]);
        $published = Lesson::factory()->for($course)->create(['is_published' => true]);
        $draft = Lesson::factory()->for($course)->create(['is_published' => false]);

        $publishedRow = Lesson::query()->select(['id', 'course_id'])->findOrFail($published->id);
        $draftRow = Lesson::query()->select(['id', 'course_id'])->findOrFail($draft->id);

        $this->assertTrue($publishedRow->isReleasedTo($student));
        $this->assertFalse($draftRow->isReleasedTo($student));
    }
}
