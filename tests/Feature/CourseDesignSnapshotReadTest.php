<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\CourseDesignAssets\CourseDesignStatsWidget;
use App\Models\Course;
use App\Models\CourseDesignAsset;
use App\Models\User;
use App\Services\Design\CourseDesignAssetService;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class CourseDesignSnapshotReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_snapshot_uses_compact_reads_without_changing_counters(): void
    {
        Http::preventStrayRequests();
        config(['design_assets.formats' => ['16:9', '4:3']]);
        $active = Course::factory()->create(['title' => 'Проверочный курс', 'is_active' => true]);
        $archived = Course::factory()->create(['is_active' => false]);
        CourseDesignAsset::create([
            'course_id' => $active->id,
            'format' => '16:9',
            'disk' => 'public',
            'path' => 'fixture/design-active.png',
            'size' => 1024,
            'width' => 100,
            'height' => 100,
        ]);
        CourseDesignAsset::create([
            'course_id' => $archived->id,
            'format' => '4:3',
            'disk' => 'public',
            'path' => 'fixture/design-archived.png',
            'size' => 2048,
            'psd_size' => 4096,
        ]);

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $snapshot = app(CourseDesignAssetService::class)->snapshot();
            $reads = collect(DB::getQueryLog())->pluck('query')->map(
                fn (string $sql): string => str_replace(['"', chr(96)], '', strtolower($sql)),
            );
            $this->assertSame([
                'courses' => 1,
                'complete' => 0,
                'missingSlots' => 1,
                'withoutPsd' => 1,
                'ratioMismatch' => 1,
                'bytesImages' => 3072,
                'bytesPsd' => 4096,
                'bytesTotal' => 7168,
            ], $snapshot);
            $this->assertCount(3, $reads);
            $this->assertFalse($reads->contains(fn (string $sql): bool => str_starts_with($sql, 'select *')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));
        $this->get('/admin/course-design')->assertOk()->assertSee('Проверочный курс');
        Livewire::withoutLazyLoading()->test(CourseDesignStatsWidget::class)
            ->assertSuccessful()
            ->assertSee('0 из 1')
            ->assertSee('Пустых слотов')
            ->assertSee(CourseDesignAssetService::formatBytes(7168));
    }
}
