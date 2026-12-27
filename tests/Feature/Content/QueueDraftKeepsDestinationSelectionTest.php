<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Filament\Resources\ContentCalendarRubricResource\Pages\ListContentCalendarRubrics;
use App\Models\ContentCalendarPublication;
use App\Models\ContentCalendarRubric;
use App\Models\ContentCalendarSlot;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

final class QueueDraftKeepsDestinationSelectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_rubric_without_its_own_channels_keeps_each_drafts_saved_selection(): void
    {
        $this->travelTo(Carbon::parse('2026-10-26 12:00:00', 'Europe/Moscow'));
        Http::preventStrayRequests();
        Queue::fake();
        config([
            'features.content_calendar' => true,
            'features.content_calendar_autopilot' => false,
            'content_calendar.channels' => [],
            'content_calendar.destinations' => [],
        ]);

        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
        $rubric = ContentCalendarRubric::create([
            'name' => 'Учебная рубрика', 'channels' => [], 'with_story' => false,
            'schedule' => [['days' => [1, 3, 5], 'time' => '18:00']],
        ]);
        $choices = [['fixture-selected'], [], null];
        $dates = ['2026-10-26 18:00', '2026-10-28 18:00', '2026-10-30 18:00'];
        $drafts = [];
        foreach ($choices as $i => $choice) {
            $drafts[] = ContentCalendarSlot::create([
                'rubric_id' => $rubric->id, 'slot_type' => ContentCalendarSlot::TYPE_MANUAL,
                'status' => ContentCalendarSlot::STATUS_DRAFT, 'slot_date' => '2026-10-26',
                'title' => 'Черновик '.$i, 'body' => '<p>Учебная запись</p>', 'destinations' => $choice,
            ]);
        }

        Livewire::test(ListContentCalendarRubrics::class)
            ->assertSee('по галочкам поста')
            ->callTableAction('enqueueDrafts', $rubric)->assertHasNoTableActionErrors();

        foreach ($drafts as $i => $draft) {
            $draft->refresh();
            $this->assertSame(ContentCalendarSlot::STATUS_SCHEDULED, $draft->status);
            $this->assertSame($dates[$i], $draft->publish_at->format('Y-m-d H:i'));
            $this->assertSame($choices[$i], $draft->destinations);
        }
        $this->assertSame(0, ContentCalendarPublication::query()->count());
        Queue::assertNothingPushed();
    }
}
