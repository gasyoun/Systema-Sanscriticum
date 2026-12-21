<?php

namespace Tests\Feature\Api;

use App\Jobs\SendZapisiBotMessageJob;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\PendingZoomLesson;
use App\Models\Teacher;
use App\Services\Telegram\PendingLessonNameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PendingZoomLessonTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret-key';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.lesson_sync.secret', self::SECRET);
    }

    /** @test */
    public function store_from_zoom_pending_creates_record(): void
    {
        $course = Course::factory()->create();

        $this->withHeader('X-Secret-Key', self::SECRET)
            ->postJson('/api/lessons/from-zoom-pending', [
                'course_id' => $course->id,
                'lesson_date' => '2026-12-14T10:00:00Z',
                'block_number' => 3,
                'teacher_telegram_id' => '471824146',
            ])
            ->assertOk()
            ->assertJson(['status' => 'success']);

        $this->assertDatabaseCount('pending_zoom_lessons', 1);
        $this->assertDatabaseHas('pending_zoom_lessons', [
            'course_id' => $course->id,
            'teacher_telegram_id' => '471824146',
        ]);
    }

    /** @test */
    public function store_from_zoom_pending_rejects_without_secret(): void
    {
        $course = Course::factory()->create();

        $this->postJson('/api/lessons/from-zoom-pending', [
            'course_id' => $course->id,
            'lesson_date' => '2026-12-14T10:00:00Z',
            'teacher_telegram_id' => '471824146',
        ])->assertStatus(401);

        $this->assertDatabaseCount('pending_zoom_lessons', 0);
    }

    /** @test */
    public function teacher_reply_creates_lesson_and_clears_pending(): void
    {
        Queue::fake();

        $teacher = Teacher::create(['name' => 'Препод']);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);

        PendingZoomLesson::create([
            'course_id' => $course->id,
            'group_id' => null,
            'block_number' => 3,
            'lesson_date' => '2026-12-14',
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
            'rutube_url' => null,
            'duration_seconds' => 5400,
            'topic' => 'Морфология',
            'teacher_telegram_id' => '471824146',
        ]);

        $handled = app(PendingLessonNameService::class)->handle([
            'chat' => ['id' => 471824146, 'type' => 'private'],
            'from' => ['id' => 471824146],
            'message_id' => 5,
            'text' => 'Сандхи и сутры 1-2',
            'date' => time(),
        ]);

        $this->assertTrue($handled);
        $this->assertDatabaseCount('pending_zoom_lessons', 0);

        $lesson = Lesson::firstOrFail();
        $this->assertSame('Сандхи и сутры 1-2', $lesson->title);
        $this->assertSame('https://youtu.be/dQw4w9WgXcQ', $lesson->youtube_url);
        $this->assertSame(5400, $lesson->duration_seconds);
        $this->assertTrue($lesson->is_published);

        Queue::assertPushed(SendZapisiBotMessageJob::class);
    }

    /** @test */
    public function reply_without_pending_is_ignored(): void
    {
        Queue::fake();

        $handled = app(PendingLessonNameService::class)->handle([
            'chat' => ['id' => 471824146, 'type' => 'private'],
            'from' => ['id' => 471824146],
            'message_id' => 5,
            'text' => 'Привет',
            'date' => time(),
        ]);

        $this->assertFalse($handled);
        $this->assertDatabaseCount('lessons', 0);
        Queue::assertNothingPushed();
    }

    /** @test */
    public function group_chat_message_is_ignored(): void
    {
        Queue::fake();

        $teacher = Teacher::create(['name' => 'Препод']);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        PendingZoomLesson::create([
            'course_id' => $course->id,
            'lesson_date' => '2026-12-14',
            'teacher_telegram_id' => '471824146',
        ]);

        // Отрицательный chat id = группа — не трогаем.
        $handled = app(PendingLessonNameService::class)->handle([
            'chat' => ['id' => -100123, 'type' => 'group'],
            'from' => ['id' => 471824146],
            'message_id' => 5,
            'text' => 'Сандхи',
            'date' => time(),
        ]);

        $this->assertFalse($handled);
        $this->assertDatabaseCount('pending_zoom_lessons', 1);
        Queue::assertNothingPushed();
    }
}
