<?php

declare(strict_types=1);

namespace App\Services\Membership;

use App\Enums\MembershipTier;
use App\Models\Course;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Арий 5000 ₽/мес открывает не всю полку (52 курса), а явный список курсов.
 * Легаси Club / Standard / Professional этим не трогаются.
 *
 * Вынесено из ClubEntitlement, чтобы файл держался под token-size-gate.
 */
final class TopArchiveAllowlist
{
    public function __construct(private readonly ClubEntitlement $entitlement) {}

    /** @return list<string> */
    public function slugs(): array
    {
        return array_values(array_filter((array) config('membership.top_archive.course_slugs', [])));
    }

    /**
     * Предикат видимости: у не-Ария всё как раньше, у Ария — только список.
     */
    public function allows(?User $user, Course $course): bool
    {
        if (! $this->entitlement->hasEntitlingTier($user, MembershipTier::Top)) {
            return true;
        }

        return $this->listed($user, $course);
    }

    /**
     * Курс входит в явный список архива Ария. Прод 14-12-2026: список —
     * источник правды, поэтому club_included для курса из списка не нужен.
     */
    public function listed(?User $user, Course $course): bool
    {
        if (! $this->entitlement->hasEntitlingTier($user, MembershipTier::Top)) {
            return false;
        }

        return in_array((string) $course->slug, $this->slugs(), true);
    }

    /**
     * Полка для витрины кабинета: у Ария к общей полке добавляются курсы из
     * явного списка (даже off-shelf), у остальных всё отфильтровывается как раньше.
     *
     * @param  Collection<int, Course>  $shelf
     * @return Collection<int, Course>
     */
    public function filterShelf(?User $user, Collection $shelf, ?Course $club): Collection
    {
        if ($this->entitlement->hasEntitlingTier($user, MembershipTier::Top)) {
            $shelf = $shelf->concat($this->offShelfCourses($club))->unique('id')->values();
        }

        return $shelf
            ->filter(fn (Course $course): bool => $this->allows($user, $course))
            ->sortBy('title')
            ->values();
    }

    /**
     * Курсы из списка, которых нет на общей полке: их всё равно надо показать
     * Арию, иначе coversCourse() откроет курс, которого не видно в кабинете.
     *
     * @return Collection<int, Course>
     */
    public function offShelfCourses(?Course $club): Collection
    {
        $slugs = $this->slugs();

        if ($slugs === []) {
            /** @var Collection<int, Course> $empty */
            $empty = Course::query()->whereRaw('1 = 0')->get();

            return $empty;
        }

        return Course::query()
            ->whereIn('slug', $slugs)
            ->where('is_active', true)
            ->when($club instanceof Course, fn ($q) => $q->whereKeyNot($club->id))
            ->get();
    }
}
