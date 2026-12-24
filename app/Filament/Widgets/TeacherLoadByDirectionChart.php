<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\Category;
use App\Models\Group;
use App\Models\Teacher;
use App\Support\RoleGate;
use App\Support\Roles;
use Filament\Widgets\ChartWidget;

/**
 * Стековая столбчатая диаграмма «нагрузка по направлениям» (H1426): один
 * teacher = один столбец, каждая серия = направление (Category), высота
 * сегмента = число групп этого преподавателя в этом направлении.
 */
class TeacherLoadByDirectionChart extends ChartWidget
{
    protected static ?string $heading = 'Нагрузка по направлениям';

    protected static ?int $sort = 1;

    protected static ?string $maxHeight = '320px';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return RoleGate::any(Roles::ADMIN, Roles::TEACHER);
    }

    protected function getData(): array
    {
        $teachers = Teacher::query()->orderBy('name');
        $user = auth()->user();
        // Таблица страницы уже режет преподавателя до своей строки.
        // График на той же странице не должен подписывать чужие имена.
        if ($user && $user->isTeacher() && ! $user->isAdminLike()) {
            $teachers->whereKey($user->teacher_id ?? 0);
        }
        $teachers = $teachers->get(['id', 'name']);
        $directions = Category::query()->orderBy('sort_order')->get(['id', 'name']);
        $counts = $teachers->isEmpty() || $directions->isEmpty() ? [] : $this->countsByDirection();

        $palette = ['#3b82f6', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#ec4899', '#14b8a6', '#f97316'];

        $datasets = $directions->values()->map(function (Category $direction, int $index) use ($teachers, $palette, $counts) {
            $data = $teachers->map(
                fn (Teacher $teacher): int => $counts[$direction->id][$teacher->id] ?? 0
            )->all();

            return [
                'label' => $direction->name,
                'data' => $data,
                'backgroundColor' => $palette[$index % count($palette)],
            ];
        })->all();

        return [
            'datasets' => $datasets,
            'labels' => $teachers->pluck('name')->all(),
        ];
    }

    /** @return array<int, array<int, int>> Число групп по направлению и преподавателю. */
    private function countsByDirection(): array
    {
        $groups = Group::query()
            ->with(['courses:id,teacher_id', 'courses.teachers:id', 'courses.categories:id'])
            ->get(['id']);

        $counts = [];
        foreach ($groups as $group) {
            // Вклад группы — один раз для каждого её преподавателя (включая
            // со-преподавателей) и каждого направления, даже с разных курсов.
            $teacherIds = [];
            foreach ($group->courses as $course) {
                if ($course->teacher_id !== null) {
                    $teacherIds[$course->teacher_id] = true;
                }
                foreach ($course->teachers as $teacher) {
                    $teacherIds[$teacher->id] = true;
                }
            }

            foreach ($group->directions() as $direction) {
                foreach ($teacherIds as $teacherId => $_) {
                    $counts[$direction->id][$teacherId] = ($counts[$direction->id][$teacherId] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getOptions(): array
    {
        return [
            'scales' => [
                'x' => ['stacked' => true],
                'y' => ['stacked' => true],
            ],
        ];
    }
}
