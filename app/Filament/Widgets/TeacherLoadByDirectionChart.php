<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\Category;
use App\Models\Course;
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
        $groupCourses = Course::query()
            ->join('course_group', 'course_group.course_id', '=', 'courses.id');

        $leadTeachers = (clone $groupCourses)
            ->select('course_group.group_id', 'courses.teacher_id')
            ->whereNotNull('courses.teacher_id')
            ->toBase();

        $coTeachers = (clone $groupCourses)
            ->join('course_teacher', 'course_teacher.course_id', '=', 'courses.id')
            ->select('course_group.group_id', 'course_teacher.teacher_id')
            ->toBase();

        $groupDirections = $groupCourses
            ->join('category_course', 'category_course.course_id', '=', 'courses.id')
            ->select('course_group.group_id', 'category_course.category_id')
            ->distinct()
            ->toBase();

        // Shared groups contribute every distinct direction to each of their
        // teachers, even when those directions come from different courses.
        $rows = Group::query()
            ->joinSub($leadTeachers->union($coTeachers), 'group_teachers', 'group_teachers.group_id', '=', 'groups.id')
            ->joinSub($groupDirections, 'group_directions', 'group_directions.group_id', '=', 'groups.id')
            ->select('group_directions.category_id', 'group_teachers.teacher_id')
            ->selectRaw('count(*) as group_count')
            ->groupBy('group_directions.category_id', 'group_teachers.teacher_id')
            ->toBase()
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $counts[$row->category_id][$row->teacher_id] = (int) $row->group_count;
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
