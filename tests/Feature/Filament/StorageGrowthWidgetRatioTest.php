<?php

namespace Tests\Feature\Filament;

use App\Filament\Widgets\StorageGrowthWidget;
use App\Models\User;
use App\Services\StorageUsageService;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StorageGrowthWidgetRatioTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('ratioCases')]
    public function test_total_row_displays_percentage_after_rounding(int $usedMb, int $limitMb, string $expected): void
    {
        Http::preventStrayRequests();
        $this->partialMock(StorageUsageService::class, function (MockInterface $mock) use ($usedMb, $limitMb) {
            $mock->shouldReceive('snapshot')->once()->andReturn([
                'directories' => [
                    ['path' => 'fixture-storage', 'bytes' => 40 * 1048576, 'limit_mb' => 100, 'ratio' => 0.4, 'level' => 'green'],
                ],
                'total_bytes' => $usedMb * 1048576,
                'total_limit_mb' => $limitMb,
                'total_level' => 'green',
                'free_disk_bytes' => null,
            ]);
            $mock->shouldReceive('growth')->once()->with('fixture-storage')->andReturn([
                'recent_bytes' => 30 * 1048576,
                'recent_days' => 30,
            ]);
        });

        Route::get('/_fixture/storage-growth-widget', fn () => Livewire::mount(StorageGrowthWidget::class, ['lazy' => false]))
            ->middleware(['web', 'auth']);
        $response = $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]))
            ->get('/_fixture/storage-growth-widget')
            ->assertOk();

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);

        $this->assertSame('40%', $xpath->evaluate('normalize-space(string(//tr[normalize-space(td[1]) = "fixture-storage"]/td[4]))'));
        $this->assertSame($expected, $xpath->evaluate('normalize-space(string(//tr[normalize-space(td[1]) = "ВСЕГО storage/app"]/td[4]))'));
    }

    public static function ratioCases(): array
    {
        return [
            'below half' => [40, 200, '20%'],
            'above half' => [110, 200, '55%'],
            'rounds percentage rather than fraction' => [41, 200, '21%'],
            'above limit' => [240, 200, '120%'],
            'no limit' => [40, 0, '0%'],
        ];
    }
}
