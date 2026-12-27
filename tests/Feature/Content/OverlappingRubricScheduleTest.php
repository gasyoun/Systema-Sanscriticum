<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Filament\Resources\ContentCalendarRubricResource\Pages\CreateContentCalendarRubric;
use App\Filament\Resources\ContentCalendarRubricResource\Pages\ListContentCalendarRubrics;
use App\Filament\Resources\ContentCalendarSlotResource\Pages\CreateContentCalendarSlot;
use App\Models\ContentCalendarRubric;
use App\Models\ContentCalendarSlot;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

final class OverlappingRubricScheduleTest extends TestCase
{
    use RefreshDatabase;

    private ContentCalendarRubric $rubric;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-25 12:00:00', 'Europe/Moscow')); // Sunday
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake(ContentCalendarSlot::MEDIA_DISK);
        config(['features.content_calendar' => true, 'features.content_calendar_autopilot' => false]);

        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
        Livewire::test(CreateContentCalendarRubric::class)
            ->fillForm(['name' => 'Учебная рубрика', 'schedule' => [
                ['days' => [1, 3], 'time' => '18:00'], ['days' => [3, 5], 'time' => '18:00'],
            ]])
            ->call('create')->assertHasNoFormErrors();
        $this->rubric = ContentCalendarRubric::query()->where('name', 'Учебная рубрика')->sole();
    }

    private function slot(string $title, ?Carbon $at = null): ContentCalendarSlot
    {
        return ContentCalendarSlot::create([
            'rubric_id' => $this->rubric->id, 'slot_type' => ContentCalendarSlot::TYPE_MANUAL,
            'status' => ContentCalendarSlot::STATUS_SCHEDULED, 'title' => $title, 'body' => '<p>Учебный текст</p>',
            'slot_date' => ($at ?? now())->toDateString(), 'publish_at' => $at,
        ]);
    }

    private function expectedTime(int $index): Carbon
    {
        return Carbon::parse('2026-10-26 18:00:00', 'Europe/Moscow')
            ->addWeeks(intdiv($index, 3))->addDays([0, 2, 4][$index % 3]);
    }

    public function test_a_post_without_a_manual_date_uses_the_first_free_run_after_eight_busy_weeks(): void
    {
        for ($i = 0; $i < 24; $i++) {
            $this->slot('Занято '.$i, $this->expectedTime($i));
        }

        Livewire::test(CreateContentCalendarSlot::class)
            ->fillForm(['rubric_id' => $this->rubric->id, 'title' => 'Следующий пост', 'body' => '<p>Учебный текст</p>'])
            ->call('create')->assertHasNoFormErrors();

        $post = $this->rubric->slots()->where('title', 'Следующий пост')->sole();
        $this->assertTrue($post->publish_at->eq($this->expectedTime(24)));
        $this->assertSame(25, $this->rubric->slots()->distinct()->count('publish_at'));
        Queue::assertNothingPushed();
    }

    public function test_reflow_dates_the_entire_queue_in_order_without_duplicate_wednesdays(): void
    {
        $posts = [];
        for ($i = 0; $i < 26; $i++) {
            $posts[] = $this->slot('Черновик '.$i);
        }

        Livewire::test(ListContentCalendarRubrics::class)
            ->callTableAction('reflow', $this->rubric)->assertHasNoTableActionErrors();

        $this->assertSame(0, $this->rubric->slots()->whereNull('publish_at')->count());
        foreach ($posts as $i => $post) {
            $this->assertTrue($post->refresh()->publish_at->eq($this->expectedTime($i)));
            $this->assertSame('Черновик '.$i, $post->title);
        }
        Queue::assertNothingPushed();
    }
}
