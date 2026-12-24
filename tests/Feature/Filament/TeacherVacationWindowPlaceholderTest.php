<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\TeacherVacationResource;
use App\Filament\Resources\TeacherVacationResource\Pages\ListTeacherVacations;
use App\Models\Teacher;
use Filament\Facades\Filament;
use Filament\Tables\Table;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class TeacherVacationWindowPlaceholderTest extends TestCase
{
    /** @param  list<string>  $expectedCells */
    #[DataProvider('vacationWindows')]
    public function test_vacation_columns_distinguish_absent_and_unknown_end_dates(
        ?string $start,
        ?string $end,
        array $expectedCells,
    ): void {
        $this->travelTo(now()->setDate(2026, 1, 5)->startOfDay());
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $teacher = (new Teacher)->forceFill([
            'id' => 42,
            'name' => 'Преподаватель фикстуры',
            'on_vacation_from' => $start,
            'on_vacation_until' => $end,
        ]);
        $table = TeacherVacationResource::table(Table::make(new ListTeacherVacations));

        $cells = [];
        foreach (['on_vacation_from', 'on_vacation_until', 'vacation_state'] as $name) {
            $column = $table->getColumn($name)->record($teacher);
            $cells[] = (new Crawler($column->render()->render()))->text();
        }

        $this->assertSame($expectedCells, $cells);
    }

    /** @return array<string, array{?string, ?string, list<string>}> */
    public static function vacationWindows(): array
    {
        return [
            'no window' => [null, null, ['—', '—', 'Занятия идут']],
            'open end' => ['2026-01-03', null, ['03.01.2026', 'уточняется', 'На каникулах']],
            'real bounds' => ['2026-01-03', '2026-01-07', ['03.01.2026', '07.01.2026', 'На каникулах']],
            'end only' => [null, '2026-01-07', ['—', '07.01.2026', 'На каникулах']],
            'future open end' => ['2026-01-07', null, ['07.01.2026', 'уточняется', 'Занятия идут']],
        ];
    }
}
