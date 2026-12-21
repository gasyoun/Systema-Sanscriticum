<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ShopCourseResource\Pages\ListShopCourses;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShopCourseResourceBadgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
    }

    /** @return array<string, array{int, string, string}> */
    public static function countForms(): array
    {
        return [
            'one' => [1, 'урок', 'час'],
            'two' => [2, 'урока', 'часа'],
            'five' => [5, 'уроков', 'часов'],
            'eleven' => [11, 'уроков', 'часов'],
            'twenty-one' => [21, 'урок', 'час'],
        ];
    }

    #[DataProvider('countForms')]
    public function test_lessons_and_hours_badges_decline_by_count(int $count, string $lessonForm, string $hourForm): void
    {
        $table = Livewire::test(ListShopCourses::class)->instance()->getTable();

        $this->assertSame($count.' '.$lessonForm, $table->getColumn('lessons_count')->formatState($count));
        $this->assertSame($count.' '.$hourForm, $table->getColumn('hours_count')->formatState($count));
    }
}
