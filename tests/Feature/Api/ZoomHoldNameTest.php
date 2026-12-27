<?php

namespace Tests\Feature\Api;

use App\Jobs\SendZapisiBotMessageJob;
use App\Models\Course;
use App\Models\Teacher;
use App\Models\User;
use App\Models\ZoomHold;
use App\Services\Telegram\ZoomHoldNameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ZoomHoldNameTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret-key';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.lesson_sync.secret', self::SECRET);
    }

    private function rawPayload(): array
    {
        return [
            'event' => 'recording.completed',
            'download_token' => 'tok123',
            'payload' => ['object' => ['id' => 'm1', 'recording_files' => []]],
        ];
    }

    /** @test */
    public function store_zoom_hold_creates_record(): void
    {
        $course = Course::factory()->create();

        $this->withHeader('X-Secret-Key', self::SECRET)
            ->postJson('/api/lessons/from-zoom-hold', [
                'course_id' => $course->id,
                'meeting_id' => 'm1',
                'teacher_telegram_id' => '471824146',
                'raw_payload' => $this->rawPayload(),
            ])
            ->assertOk()
            ->assertJson(['status' => 'success']);

        $this->assertDatabaseCount('zoom_holds', 1);
        $this->assertDatabaseHas('zoom_holds', [
            'course_id' => $course->id,
            'meeting_id' => 'm1',
            'teacher_telegram_id' => '471824146',
        ]);
    }

    /** @test */
    public function store_zoom_hold_rejects_without_secret(): void
    {
        $course = Course::factory()->create();

        $this->postJson('/api/lessons/from-zoom-hold', [
            'course_id' => $course->id,
            'meeting_id' => 'm1',
            'teacher_telegram_id' => '471824146',
            'raw_payload' => $this->rawPayload(),
        ])->assertStatus(401);

        $this->assertDatabaseCount('zoom_holds', 0);
    }

    /** @test */
    public function teacher_reply_retriggers_n8n_with_name_and_clears_hold(): void
    {
        Queue::fake();
        Http::fake();
        config()->set('services.n8n.zoom_webhook_url', 'https://n8n.test/webhook/zoom');

        $teacher = Teacher::create(['name' => 'Препод']);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        User::factory()->create([
            'role' => 'teacher',
            'teacher_id' => $teacher->id,
            'telegram_id' => '471824146',
        ]);

        ZoomHold::create([
            'course_id' => $course->id,
            'meeting_id' => 'm1',
            'teacher_telegram_id' => '471824146',
            'raw_payload' => $this->rawPayload(),
        ]);

        $handled = app(ZoomHoldNameService::class)->handle([
            'chat' => ['id' => 471824146, 'type' => 'private'],
            'from' => ['id' => 471824146],
            'message_id' => 5,
            'text' => 'Сандхи и сутры 1-2',
            'date' => time(),
        ]);

        $this->assertTrue($handled);
        $this->assertDatabaseCount('zoom_holds', 0);

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), 'https://n8n.test/webhook/zoom')
                && ($request['lesson_name'] ?? null) === 'Сандхи и сутры 1-2';
        });

        Queue::assertPushed(SendZapisiBotMessageJob::class);
    }

    /** @test */
    public function reply_without_hold_is_ignored(): void
    {
        Queue::fake();

        $handled = app(ZoomHoldNameService::class)->handle([
            'chat' => ['id' => 471824146, 'type' => 'private'],
            'from' => ['id' => 471824146],
            'message_id' => 5,
            'text' => 'Привет',
            'date' => time(),
        ]);

        $this->assertFalse($handled);
        Queue::assertNothingPushed();
    }

    /** @test */
    public function group_chat_message_is_ignored(): void
    {
        Queue::fake();

        $teacher = Teacher::create(['name' => 'Препод']);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        ZoomHold::create([
            'course_id' => $course->id,
            'meeting_id' => 'm1',
            'teacher_telegram_id' => '471824146',
            'raw_payload' => $this->rawPayload(),
        ]);

        $handled = app(ZoomHoldNameService::class)->handle([
            'chat' => ['id' => -100123, 'type' => 'group'],
            'from' => ['id' => 471824146],
            'message_id' => 5,
            'text' => 'Сандхи',
            'date' => time(),
        ]);

        $this->assertFalse($handled);
        $this->assertDatabaseCount('zoom_holds', 1);
        Queue::assertNothingPushed();
    }
}
