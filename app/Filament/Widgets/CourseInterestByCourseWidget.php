<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\CourseInterestRequestResource;
use App\Models\Course;
use App\Models\CourseInterestRequest;
use App\Support\RoleGate;
use App\Support\Roles;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * «Спрос есть — запустим» (H5066): счётчик заявок интереса по курсам с тремя
 * интентами. Порог возобновления (revive_threshold) подсвечивается, когда
 * заявок «revive» набралось достаточно. Курс-анонсы без карточки (course_title
 * без course_id) в эту таблицу не попадают — они видны в ленте заявок.
 */
class CourseInterestByCourseWidget extends TableWidget
{
    protected static ?string $heading = 'Спрос по курсам';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return RoleGate::any(Roles::ADMIN, Roles::MANAGER);
    }

    public function table(Table $table): Table
    {
        $counts = CourseInterestRequest::query()
            ->whereNotNull('course_id')
            ->select('course_id')
            ->selectRaw(<<<'SQL'
                COUNT(CASE WHEN intent = ? THEN 1 END) AS join_count,
                COUNT(CASE WHEN intent = ? THEN 1 END) AS recording_count,
                COUNT(CASE WHEN intent = ? THEN 1 END) AS revive_count
                SQL, [
                CourseInterestRequest::INTENT_JOIN,
                CourseInterestRequest::INTENT_RECORDING,
                CourseInterestRequest::INTENT_REVIVE,
            ])
            ->groupBy('course_id');

        return $table
            ->query(
                Course::query()
                    ->joinSub($counts, 'interest_counts', 'interest_counts.course_id', '=', 'courses.id')
                    ->select('courses.id', 'courses.title', 'courses.revive_threshold', 'interest_counts.join_count', 'interest_counts.recording_count', 'interest_counts.revive_count')
                    ->orderByDesc('join_count')
            )
            ->paginated(false)
            ->columns([
                TextColumn::make('title')
                    ->label('Курс')
                    ->url(fn (Course $record): string => CourseInterestRequestResource::getUrl('index'))
                    ->description(fn (Course $record): string => $record->revive_threshold !== null
                        ? 'Порог возобновления: '.$record->revive_threshold
                        : ''),
                TextColumn::make('join_count')
                    ->label('В набор')
                    ->alignCenter(),
                TextColumn::make('recording_count')
                    ->label('Запись')
                    ->alignCenter(),
                TextColumn::make('revive_count')
                    ->label('Возобновить')
                    ->alignCenter()
                    ->color(fn (Course $record): string => $record->revive_threshold !== null
                        && $record->revive_count >= $record->revive_threshold
                        ? 'success'
                        : 'gray')
                    ->description(fn (Course $record): string => $record->revive_threshold !== null
                        && $record->revive_count >= $record->revive_threshold
                        ? 'Порог достигнут!'
                        : ''),
                TextColumn::make('interests_total')
                    ->label('Всего')
                    ->alignCenter()
                    ->state(fn (Course $record): string => (string) ($record->join_count + $record->recording_count + $record->revive_count)),
            ]);
    }
}
