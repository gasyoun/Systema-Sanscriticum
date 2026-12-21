<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Models\ContentCalendarPublication;
use App\Models\ContentCalendarSlot;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ContentCalendarSlotProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_loads_only_publication_status_and_relation_keys(): void
    {
        config([
            'features.content_calendar' => true,
            'content_calendar.destinations' => [
                'tg_a' => ['platform' => 'telegram', 'label' => 'Учебный канал A', 'chat_id' => '@fixture_a'],
                'tg_b' => ['platform' => 'telegram', 'label' => 'Учебный канал B', 'chat_id' => '@fixture_b'],
            ],
        ]);
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $slot = ContentCalendarSlot::create([
            'slot_date' => '2030-01-03',
            'slot_type' => ContentCalendarSlot::TYPE_EVERGREEN,
            'status' => ContentCalendarSlot::STATUS_DRAFT,
            'title' => 'Проверка двух публикаций',
            'destinations' => ['tg_a', 'tg_b'],
        ]);
        ContentCalendarSlot::create([
            'slot_date' => '2030-01-04',
            'slot_type' => ContentCalendarSlot::TYPE_EVERGREEN,
            'status' => ContentCalendarSlot::STATUS_DRAFT,
            'title' => 'Слот без публикации',
        ]);
        foreach (['tg_a' => ContentCalendarPublication::STATUS_PUBLISHED, 'tg_b' => ContentCalendarPublication::STATUS_FAILED] as $destination => $status) {
            ContentCalendarPublication::create([
                'content_calendar_slot_id' => $slot->id,
                'destination' => $destination,
                'status' => $status,
                'attempts' => 1,
            ]);
        }

        DB::enableQueryLog();
        try {
            $response = $this->actingAs($admin)->get('/admin/content-calendar-slots');
            $reads = collect(DB::getQueryLog())->pluck('query')->filter(
                fn (string $sql): bool => str_starts_with(strtolower($sql), 'select')
                    && str_contains($sql, 'content_calendar_publications'),
            )->values();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $response->assertOk()
            ->assertSee('Проверка двух публикаций')
            ->assertSee('Слот без публикации')
            ->assertSee('вышло 1/2, ошибок: 1');
        $this->assertCount(1, $reads);
        $projection = strtolower(str_replace(['"', '`'], '', $reads[0]));
        $this->assertStringStartsWith('select id, content_calendar_slot_id, status from content_calendar_publications', $projection);
    }
}
