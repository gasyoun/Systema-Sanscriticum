<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\BuhlerCohortReleaseState;
use App\Models\Course;
use App\Models\Group;
use App\Models\User;
use App\Support\BuhlerLessonPages;
use App\Support\Impersonation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BuhlerCohortReleaseStateWriter
{
    public static function canWrite(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && $actor->isSuperAdmin() && ! Impersonation::isActive();
    }

    public function record(
        int $courseId,
        int $groupId,
        int $expectedGeneration,
        int $lastCompleted,
        CarbonImmutable $confirmedAt,
        string $evidence,
        bool $enabled,
        bool $correction,
    ): BuhlerCohortReleaseState {
        abort_unless(self::canWrite(), 403);
        $actorId = (int) auth()->id();

        if ($lastCompleted < 0 || $lastCompleted > BuhlerCohortReleaseState::MAX_CHAPTER
            || $expectedGeneration < 0 || $confirmedAt->isFuture()
            || ! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9:_-]{7,119}\z/', $evidence)) {
            throw ValidationException::withMessages(['data.evidence' => 'Нужны корректная граница, время подтверждения и короткий служебный ID.']);
        }

        return DB::transaction(function () use ($courseId, $groupId, $expectedGeneration, $lastCompleted, $confirmedAt, $evidence, $enabled, $correction, $actorId): BuhlerCohortReleaseState {
            // Serialize all first and subsequent publications for this course.
            $course = Course::query()->whereKey($courseId)->lockForUpdate()->first();

            $group = Group::query()->whereKey($groupId)->lockForUpdate()->first();

            if (! $course?->is_active || $course->slug !== BuhlerLessonPages::COURSE_SLUG
                || $group === null || ($enabled && $group->status !== Group::STATUS_ACTIVE)
                || $course->groups()->where('groups.id', $groupId)->count() !== 1) {
                throw ValidationException::withMessages(['data.group_id' => 'Указанный поток не подтверждён для канонического курса.']);
            }

            $latest = app(BuhlerCohortReleaseStateReader::class)->latest($courseId, $groupId);
            $generation = $latest?->generation ?? 0;
            if ($generation !== $expectedGeneration) {
                throw ValidationException::withMessages(['data.expected_generation' => 'Опубликована другая версия. Перечитайте текущую границу.']);
            }
            if ($latest !== null && (! $correction && ($latest->live_course_id !== $courseId || $latest->live_group_id !== $groupId))) {
                throw ValidationException::withMessages(['data.correction' => 'Связь старой отметки с курсом или потоком утрачена. Нужна новая проверенная поправка.']);
            }
            // First receipt may document the entire historical prefix. Later
            // changes may only advance one chapter or be an explicit correction.
            if ($latest !== null && ((! $correction && $lastCompleted !== $latest->last_completed_chapter && $lastCompleted !== $latest->last_completed_chapter + 1)
                || $confirmedAt->lt($latest->confirmed_at))) {
                throw ValidationException::withMessages(['data.last_completed_chapter' => 'Нужна последовательная отметка или явная поправка, с неустаревшим источником.']);
            }

            return BuhlerCohortReleaseState::query()->create([
                'course_id' => $courseId,
                'group_id' => $groupId,
                'live_course_id' => $courseId,
                'live_group_id' => $groupId,
                'edition_key' => BuhlerCohortReleaseState::EDITION,
                'last_completed_chapter' => $lastCompleted,
                'generation' => $generation + 1,
                'enabled' => $enabled,
                'confirmed_at' => $confirmedAt->setTimezone(config('app.timezone')),
                'evidence_ref' => $evidence,
                'actor_id' => $actorId,
            ]);
        });
    }
}
