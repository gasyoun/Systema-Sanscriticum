<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Widgets\TeacherLoadByDirectionChart;
use App\Models\Category;
use App\Models\Group;
use App\Models\Teacher;
use App\Support\RoleGate;
use App\Support\Roles;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Отчёт «Нагрузка преподавателей» (H1426, wave 1a): сколько групп ведёт каждый
 * преподаватель, с разбивкой по направлению. Направление — производная величина
 * (Group::directions(), не поле), см. ARCHITECTURE_SYSTEMA_TEACHER_LOAD_PUBLIC_SCHEDULE.md.
 */
class TeacherLoad extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $navigationGroup = 'Обучение';

    protected static ?string $navigationLabel = 'Нагрузка преподавателей';

    protected static ?string $title = 'Нагрузка преподавателей';

    public function getSubheading(): ?string
    {
        return 'Сейчас: все группы, привязанные к курсам преподавателя. Без отсечки по месяцу и без учебного года — это не «нагрузка за август».';
    }

    protected static ?string $slug = 'teacher-load';

    protected static string $view = 'filament.pages.teacher-load';

    public static function canAccess(): bool
    {
        return RoleGate::any(Roles::ADMIN, Roles::TEACHER);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    protected function getHeaderWidgets(): array
    {
        return [TeacherLoadByDirectionChart::class];
    }

    /** @var array<int, Collection<int, Group>> */
    private array $groupsByTeacher = [];

    /** @return Collection<int, Group> */
    private function groupsForRow(Teacher $teacher): Collection
    {
        return $this->groupsByTeacher[$teacher->id] ??= $teacher->groupsLed();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query($this->baseQuery())
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Преподаватель')
                    ->weight('medium'),

                Tables\Columns\TextColumn::make('groups_led_count')
                    ->label('Всего групп')
                    ->getStateUsing(fn (Teacher $record) => $this->groupsForRow($record)->count()),

                Tables\Columns\TextColumn::make('directions')
                    ->label('Направления')
                    ->badge()
                    ->getStateUsing(
                        fn (Teacher $record) => $this->groupsForRow($record)
                            ->flatMap(fn ($group) => $group->directions())
                            ->unique('id')
                            ->pluck('name')
                            ->all()
                    ),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('direction')
                    ->label('Направление')
                    ->options(fn () => Category::orderBy('sort_order')->pluck('name', 'id'))
                    ->query(function (Builder $query, array $data) {
                        $categoryId = $data['value'] ?? null;

                        if (! $categoryId) {
                            return $query;
                        }

                        // Shared groups display directions from all of their linked courses.
                        $matchesDirection = fn (Builder $categories): Builder => $categories->whereKey($categoryId);

                        return $query->where(fn (Builder $teachers) => $teachers
                            ->whereHas('courses.groups.courses.categories', $matchesDirection)
                            ->orWhereHas('coTaughtCourses.groups.courses.categories', $matchesDirection));
                    }),
            ]);
    }

    /** Админ видит всех преподавателей; преподаватель — только свою строку. */
    private function baseQuery(): Builder
    {
        $query = Teacher::query();
        $user = auth()->user();

        if ($user && $user->isTeacher() && ! $user->isAdminLike()) {
            $query->whereKey($user->teacher_id);
        }

        return $query;
    }
}
