<?php

declare(strict_types=1);

namespace Tests\Feature\Banners;

use App\Filament\Pages\LessonBanners;
use App\Models\Group;
use App\Models\LessonBanner;
use App\Models\Schedule;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LessonBannerListingOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_first_page_lists_the_nearest_lessons_before_older_banner_ids(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Storage::shouldReceive('disk')->never();
        config(['features.lesson_banners' => false]);
        $this->travelTo(now()->setDate(2026, 12, 19)->setTime(12, 0));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        for ($i = 1; $i <= 10; $i++) {
            $this->banner('Учебная будущая '.$i, now()->addDays($i));
        }
        $this->banner('Учебная ближайшая', now()->addHour());
        $this->banner('Учебная в тот же час', now()->addHour());
        $this->banner('Учебная на границе суток', now()->subDay());
        $this->banner('Учебная отменённая', now()->addDays(3)->addMinute(), deleted: true);
        $this->banner('Учебная архивная', now()->subDays(2));

        $page = new LessonBanners;
        $page->setId('fixture-lesson-banners');
        $page->mountInteractsWithTable();
        $page->bootedInteractsWithTable();

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $records = $page->getTableRecords();
            $this->assertSame(14, $records->total());
            $this->assertSame([
                'Учебная на границе суток',
                'Учебная ближайшая',
                'Учебная в тот же час',
                'Учебная будущая 1',
                'Учебная будущая 2',
                'Учебная будущая 3',
                'Учебная отменённая',
                'Учебная будущая 4',
                'Учебная будущая 5',
                'Учебная будущая 6',
            ], $records->getCollection()->map(fn (LessonBanner $b): string => $b->schedule->group->name)->all());
            $this->assertCount(4, DB::getQueryLog());
            foreach ($records as $record) {
                $this->assertEqualsCanonicalizing(
                    ['id', 'start', 'group_id', 'deleted_at'],
                    array_keys($record->schedule->getAttributes()),
                );
            }
            $this->assertTrue($records->getCollection()->first(fn (LessonBanner $b): bool => $b->schedule->group->name === 'Учебная отменённая')->schedule->trashed());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        // A separately resolved action record still carries the full schedule.
        $resolved = $page->getTableRecord((string) $records->first()->id);
        $this->assertArrayHasKey('title', $resolved->schedule->getAttributes());

        $page->tableSortColumn = 'schedule.start';
        $page->tableSortDirection = 'desc';
        $descendingQuery = $page->getFilteredSortedTableQuery();
        $this->assertContains(
            ['column' => 'lesson_banners.id', 'direction' => 'asc'],
            $descendingQuery->getQuery()->orders,
        );
        $descending = $descendingQuery->get()
            ->map(fn (LessonBanner $b): string => $b->schedule->group->name);
        $this->assertSame('Учебная будущая 10', $descending->first());
        $this->assertSame([
            'Учебная будущая 4',
            'Учебная отменённая',
            'Учебная будущая 3',
        ], $descending->slice(6, 3)->values()->all());
        $this->assertSame([
            'Учебная ближайшая',
            'Учебная в тот же час',
            'Учебная на границе суток',
        ], $descending->take(-3)->values()->all());

        $this->get('/admin/lesson-banners')
            ->assertOk()
            ->assertSeeInOrder([
                'Учебная на границе суток',
                'Учебная ближайшая',
                'Учебная в тот же час',
                'Учебная будущая 1',
                'Учебная будущая 3',
                'Учебная отменённая',
                'Учебная будущая 4',
            ])
            ->assertDontSee('Учебная будущая 10')
            ->assertDontSee('Учебная архивная');

        Queue::assertNothingPushed();
    }

    private function banner(string $groupName, Carbon $start, bool $deleted = false): void
    {
        $group = Group::factory()->create(['name' => $groupName]);
        $schedule = Schedule::create([
            'title' => 'Учебное занятие',
            'group_id' => $group->id,
            'start' => $start,
        ]);
        if ($deleted) {
            DB::table('schedules')->where('id', $schedule->id)->update(['deleted_at' => now()]);
        }

        LessonBanner::create([
            'schedule_id' => $schedule->id,
            'render_status' => LessonBanner::NO_TEMPLATE,
        ]);
    }
}
