<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\BuhlerCohortReleaseState;
use App\Models\Course;
use App\Models\Group;
use App\Models\User;
use App\Support\BuhlerLessonPages;
use Illuminate\Support\Facades\Schema;

class BuhlerCohortReleaseStateReader
{
    public function forStudent(User $user, Course $course): ?BuhlerCohortReleaseState
    {
        if (! $user->exists || ! $course->exists || ! $course->is_active
            || $course->slug !== BuhlerLessonPages::COURSE_SLUG
            || ! Schema::hasTable('buhler_cohort_release_states')) {
            return null;
        }

        $course = Course::query()->whereKey($course->id)
            ->where('slug', BuhlerLessonPages::COURSE_SLUG)->where('is_active', true)->first();
        if ($course === null) {
            return null;
        }

        // This is eligibility for the new preview only, not a replacement for
        // existing entitlements (including paid materials of former students).
        $cohorts = $user->activeGroups()
            ->whereIn('groups.id', $course->groups()->select('groups.id'))
            ->pluck('groups.id')->map(fn ($id): int => (int) $id)->unique()->values();

        if ($cohorts->count() !== 1 || ! Group::query()->whereKey($cohorts->first())->where('status', Group::STATUS_ACTIVE)->exists()) {
            return null;
        }

        // Check enabled on the latest row, never fall back to an older enabled row.
        $state = $this->latest($course->id, $cohorts->first());

        return $state?->enabled && $state->live_course_id === (int) $course->id
            && $state->live_group_id === (int) $cohorts->first()
            && $state->last_completed_chapter >= 0
            && $state->last_completed_chapter <= BuhlerCohortReleaseState::MAX_CHAPTER
            && $state->generation >= 1 && $state->confirmed_at !== null
            && $state->confirmed_at->lte(now()) && filled($state->evidence_ref)
            ? $state
            : null;
    }

    public function latest(int $courseId, int $groupId): ?BuhlerCohortReleaseState
    {
        return BuhlerCohortReleaseState::query()
            ->where('course_id', $courseId)
            ->where('group_id', $groupId)
            ->where('edition_key', BuhlerCohortReleaseState::EDITION)
            ->orderByDesc('generation')->first();
    }
}
