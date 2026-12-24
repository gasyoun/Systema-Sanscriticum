<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Widgets\StudentStatsOverview;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class StudentStatsOverviewEmptyCountTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('studentCounts')]
    public function test_display_uses_real_student_count_and_safe_divisor_only_for_calculations(
        bool $hasStudents,
        string $studentCount,
        string $botCount,
        string $botPercent,
    ): void {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        if ($hasStudents) {
            User::factory()->create(['is_admin' => false, 'telegram_id' => 999_999_999_999]);
            User::factory()->create(['is_admin' => false]);
        }

        $stats = $this->renderStats();
        $this->assertSame('0 ₽', $stats['Общая выручка']['value']);
        $this->assertSame('0 ₽', $stats['LTV Студента']['value']);
        $this->assertSame('0', $stats['Оплат в месяц (среднее)']['value']);
        $this->assertSame('За последние 12 завершённых мес.', $stats['Оплат в месяц (среднее)']['description']);
        $this->assertSame($botPercent, $stats['Подключили бота']['description']);
        $this->assertSame($studentCount, $stats['Всего студентов']['value']);
        $this->assertSame($botCount, $stats['Подключили бота']['value']);
    }

    /** @return array<string, array{bool, string, string, string}> */
    public static function studentCounts(): array
    {
        return [
            'no students' => [false, '0', '0 из 0', '0% студентов в TG/VK'],
            'one of two connected' => [true, '2', '1 из 2', '50% студентов в TG/VK'],
        ];
    }

    /** @return array<string, array{value: string, description: string}> */
    private function renderStats(): array
    {
        $html = Livewire::mount(StudentStatsOverview::class, ['lazy' => false]);
        $cards = (new Crawler($html))->filter('.fi-wi-stats-overview-stat');
        $this->assertCount(5, $cards);

        $stats = [];
        foreach ($cards->each(fn (Crawler $card): array => [
            $card->filter('.fi-wi-stats-overview-stat-label')->text(),
            [
                'value' => $card->filter('.fi-wi-stats-overview-stat-value')->text(),
                'description' => $card->filter('.fi-wi-stats-overview-stat-description')->text(),
            ],
        ]) as [$label, $stat]) {
            $stats[$label] = $stat;
        }

        return $stats;
    }
}
