<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Filament\Resources\ContentCalendarSlotResource\Pages\CreateContentCalendarSlot;
use App\Filament\Resources\ContentCalendarSlotResource\Pages\EditContentCalendarSlot;
use App\Filament\Resources\ContentCalendarSlotResource\Pages\ListContentCalendarSlots;
use App\Models\ContentCalendarPublication;
use App\Models\ContentCalendarSlot;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ManualCalendarSlotRescheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-25 12:00', 'Europe/Moscow'));
        config(['features.content_calendar' => true, 'content_calendar.destinations' => []]);
        Http::fake();
        Queue::fake();
        Storage::fake(ContentCalendarSlot::MEDIA_DISK);
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
    }

    public function test_a_manual_posts_calendar_date_follows_its_new_moscow_month(): void
    {
        Livewire::test(CreateContentCalendarSlot::class)
            ->fillForm(['title' => 'Monthly notes', 'body' => '<p>Draft notes</p>', 'publish_at' => '2026-10-30 20:00'])
            ->call('create')
            ->assertHasNoFormErrors();
        $slot = ContentCalendarSlot::query()->sole();
        $this->assertTrue(ContentCalendarSlot::query()->forMonth(2026, 10)->whereKey($slot)->exists());

        $this->reschedule($slot);
        Livewire::test(ListContentCalendarSlots::class)
            ->assertCanSeeTableRecords([$slot])
            ->assertTableColumnStateSet('slot_date', Carbon::parse('2026-11-01'), $slot->getKey());
        $this->assertFalse(ContentCalendarSlot::query()->forMonth(2026, 10)->whereKey($slot)->exists());
        $this->assertTrue(ContentCalendarSlot::query()->forMonth(2026, 11)->whereKey($slot)->exists());
        $this->assertSame(ContentCalendarSlot::STATUS_SCHEDULED, $slot->refresh()->status);
        $this->assertFalse($slot->publications()->exists());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    #[DataProvider('independentCalendarDates')]
    public function test_rescheduling_does_not_move_reserved_or_historical_dates(array $overrides, bool $hasPublication = false): void
    {
        $slot = ContentCalendarSlot::create(array_replace([
            'slot_date' => '2026-10-30', 'publish_at' => '2026-10-30 20:00',
            'slot_type' => ContentCalendarSlot::TYPE_MANUAL, 'source_kind' => 'admin',
            'status' => ContentCalendarSlot::STATUS_SCHEDULED, 'title' => 'Notes', 'body' => '<p>Notes</p>',
        ], $overrides));
        if ($hasPublication) {
            $slot->publications()->create(['destination' => 'test-only', 'status' => ContentCalendarPublication::STATUS_PUBLISHED]);
        }

        $oldDay = $slot->slot_date->toDateString();
        $this->reschedule($slot);
        $this->assertSame($oldDay, $slot->refresh()->slot_date->toDateString());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public static function independentCalendarDates(): array
    {
        return [
            'reserved editorial cell' => [['slot_type' => ContentCalendarSlot::TYPE_EVERGREEN]],
            'imported source' => [['source_kind' => ContentCalendarSlot::SOURCE_TG_CHANNEL]],
            'separate plan date' => [['slot_date' => '2026-10-28']],
            'published' => [['status' => ContentCalendarSlot::STATUS_PUBLISHED]],
            'partially published' => [[], true],
        ];
    }

    private function reschedule(ContentCalendarSlot $slot): void
    {
        Livewire::test(EditContentCalendarSlot::class, ['record' => $slot->getRouteKey()])
            ->set('data.publish_at', '2026-11-01 00:05')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('2026-11-01 00:05', $slot->refresh()->publish_at->format('Y-m-d H:i'));
    }
}
