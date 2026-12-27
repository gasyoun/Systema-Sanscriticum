<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use App\Models\ZoomHold;
use App\Services\Telegram\DateAwareCancelService;
use App\Services\Telegram\ScheduleConfirmService;
use App\Services\Telegram\TelegramCommandAcl;
use App\Services\Telegram\VacationCommandService;
use App\Services\Telegram\ZoomHoldNameService;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class TelegramTeacherRoleGateTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT_ID = '-100555';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 9, 15, 12, 0, 0));
        Queue::fake();
    }

    public function test_accountant_with_a_teacher_card_cannot_set_vacation_or_cancel_a_class(): void
    {
        [$teacher, $group] = $this->world();
        $this->panelUser(Roles::ACCOUNTANT, $teacher->id, 7001);

        $this->assertNull(app(TelegramCommandAcl::class)->resolve(7001)['teacher']);

        app(VacationCommandService::class)->handle($this->message('Каникулы с 23.09 по 06.10', 7001));
        $this->assertNull($teacher->fresh()->on_vacation_from);

        $row = $this->classOn($group, now()->addDays(10)->format('Y-m-d'));
        $before = $row->start->toDateTimeString();
        Redis::shouldReceive('set')->andReturn(true);
        app(DateAwareCancelService::class)->handle($this->message('Отмена '.$row->start->format('d.m'), 7001, 901));

        $this->assertSame($before, $row->fresh()->start->toDateTimeString());
    }

    public function test_student_with_a_teacher_card_cannot_set_vacation(): void
    {
        [$teacher] = $this->world();
        $this->panelUser(null, $teacher->id, 7002);

        app(VacationCommandService::class)->handle($this->message('Каникулы с 23.09 по 06.10', 7002));

        $this->assertNull($teacher->fresh()->on_vacation_from);
    }

    public function test_teacher_chat_and_schedule_draft_skip_a_non_teacher_card(): void
    {
        config()->set('services.lesson_sync.secret', 'test-secret-key');
        [$teacher, $group] = $this->world();
        $this->panelUser(null, $teacher->id, 111001);
        $this->panelUser(Roles::TEACHER, $teacher->id, 222002);

        $this->withHeader('X-Secret-Key', 'test-secret-key')
            ->getJson('/api/lessons/teacher-chat?course_id='.$teacher->courses()->value('id'))
            ->assertOk()
            ->assertJson(['telegram_id' => '222002']);

        $this->assertSame('222002', app(ScheduleConfirmService::class)->teacherDmChatId($group));
    }

    public function test_non_teacher_card_cannot_name_a_held_zoom_lesson(): void
    {
        Http::fake(['https://n8n.example/zoom' => Http::response(['ok' => true], 200)]);
        config()->set('services.n8n.zoom_webhook_url', 'https://n8n.example/zoom');
        [$teacher] = $this->world();
        $this->panelUser(null, $teacher->id, 111001);

        ZoomHold::create([
            'course_id' => $teacher->courses()->value('id'),
            'meeting_id' => 'm-card',
            'teacher_telegram_id' => '111001',
            'raw_payload' => ['meeting' => 'm-card'],
        ]);

        $handled = app(ZoomHoldNameService::class)->handle([
            'chat' => ['id' => 111001, 'type' => 'private'],
            'from' => ['id' => 111001],
            'text' => 'Чужое название',
        ]);

        $this->assertFalse($handled);
        $this->assertSame(1, ZoomHold::count());
        Http::assertNothingSent();
    }

    public function test_former_course_teacher_cannot_name_a_held_zoom_lesson(): void
    {
        Http::fake(['https://n8n.example/zoom' => Http::response(['ok' => true], 200)]);
        config()->set('services.n8n.zoom_webhook_url', 'https://n8n.example/zoom');
        [$teacher] = $this->world();
        $this->panelUser(Roles::TEACHER, $teacher->id, 471824146);
        $courseId = $teacher->courses()->value('id');

        ZoomHold::create([
            'course_id' => $courseId,
            'meeting_id' => 'm-reassign',
            'teacher_telegram_id' => '471824146',
            'raw_payload' => ['meeting' => 'm-reassign'],
        ]);

        $replacement = Teacher::create(['name' => 'Новый']);
        Course::query()->whereKey($courseId)->update(['teacher_id' => $replacement->id]);

        $handled = app(ZoomHoldNameService::class)->handle([
            'chat' => ['id' => 471824146, 'type' => 'private'],
            'from' => ['id' => 471824146],
            'text' => 'Название после смены',
        ]);

        $this->assertFalse($handled);
        $this->assertSame(1, ZoomHold::count());
        Http::assertNothingSent();
    }

    public function test_teacher_role_still_sets_own_vacation(): void
    {
        [$teacher] = $this->world();
        $this->panelUser(Roles::TEACHER, $teacher->id, 7003);

        app(VacationCommandService::class)->handle($this->message('Каникулы с 23.09 по 06.10', 7003));

        $this->assertSame('2026-09-23', $teacher->fresh()->on_vacation_from?->toDateString());
    }

    /** @return array{0: Teacher, 1: Group} */
    private function world(): array
    {
        $teacher = Teacher::create(['name' => 'Карточка']);
        $course = Course::create([
            'title' => 'Курс карточки',
            'slug' => 'tg-teacher-role-gate',
            'teacher_id' => $teacher->id,
        ]);
        $group = Group::create(['name' => 'Группа карточки', 'telegram_chat_id' => self::CHAT_ID]);
        $course->groups()->attach($group->id);

        return [$teacher, $group];
    }

    private function panelUser(?string $role, int $teacherId, int $telegramId): void
    {
        User::create([
            'name' => 'Карточка '.$telegramId,
            'email' => 'card-'.$telegramId.'@example.test',
            'password' => bcrypt('secret123'),
            'role' => $role,
            'teacher_id' => $teacherId,
            'telegram_id' => $telegramId,
        ]);
    }

    private function classOn(Group $group, string $date): Schedule
    {
        return Schedule::create([
            'title' => 'Занятие карточки',
            'start' => $date.' 20:00:00',
            'end' => $date.' 21:00:00',
            'group_id' => $group->id,
            'link' => 'https://zoom.us/j/x',
        ]);
    }

    /** @return array<string, mixed> */
    private function message(string $text, int $fromId, int $messageId = 900): array
    {
        return [
            'chat' => ['id' => self::CHAT_ID, 'type' => 'supergroup'],
            'message_id' => $messageId,
            'from' => ['id' => $fromId],
            'text' => $text,
        ];
    }
}
