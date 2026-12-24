<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\CourseFavorite;
use App\Support\RoleGate;
use App\Support\Roles;
use Filament\Widgets\ChartWidget;

/**
 * H5134 — «Направления по сердцам»: агрегат сердечек «Избранного» по
 * категории курса (направлению), топ-8. Карточки ждуна без карточки курса
 * (waitlist_slug-сердечки) и курсы без категории попадают в «Без направления».
 * Отдельный сигнал от голосов ждуна — WaitlistVote не учитывается.
 */
class FavoritesByDirectionChart extends ChartWidget
{
    protected static ?string $heading = 'Направления по сердцам';

    protected static ?int $sort = 2;

    protected static ?string $maxHeight = '320px';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return RoleGate::any(Roles::ADMIN, Roles::MANAGER);
    }

    protected function getData(): array
    {
        $byDirection = CourseFavorite::query()
            ->whereNotNull('course_favorites.course_id')
            ->join('category_course', 'category_course.course_id', '=', 'course_favorites.course_id')
            ->join('categories', 'categories.id', '=', 'category_course.category_id')
            ->selectRaw('categories.name as name, categories.slug as slug, count(*) as hearts')
            ->groupBy('categories.id', 'categories.name', 'categories.slug')
            ->orderByDesc('hearts')
            ->limit(8)
            ->toBase()->get();

        // Distinct categories may share a display name; keep their counts separate.
        $nameCounts = $byDirection->countBy('name');
        $labels = $byDirection->map(fn ($row): string => $nameCounts[$row->name] > 1 || $row->name === 'Без направления'
            ? $row->name.' ('.$row->slug.')'
            : $row->name)->all();
        $hearts = $byDirection->pluck('hearts')->all();

        // Курсы без категории и waitlist-анонсы считаем независимо от топ-8.
        $uncategorized = CourseFavorite::query()
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('category_course')
                ->join('categories', 'categories.id', '=', 'category_course.category_id')
                ->whereColumn('category_course.course_id', 'course_favorites.course_id'))
            ->count();
        if ($uncategorized > 0) {
            $labels[] = 'Без направления';
            $hearts[] = $uncategorized;
        }

        return [
            'datasets' => [
                [
                    'label' => 'Сердца',
                    'data' => $hearts,
                    'backgroundColor' => '#f43f5e',
                ],
            ],
            'labels' => $labels,
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getOptions(): array
    {
        return [
            'indexAxis' => 'y',
            'plugins' => [
                'legend' => ['display' => false],
            ],
            'scales' => [
                'x' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]],
            ],
        ];
    }
}
