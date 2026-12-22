<?php

declare(strict_types=1);

namespace App\Services\Access;

/**
 * Policy for newly released PUPIL material only; does not change the base lesson
 * or teaching archives. Inputs MUST come from trusted server-side sources on
 * the same pupil, cohort and course. Never pass a request's "kind" or "paid".
 */
final class BuhlerChapterWindow
{
    public const PUPIL_MATERIAL = 'approved_pupil_material';

    public const SHIKSHA_SUPPLEMENT = 'approved_pupil_shiksha_supplement';

    public const LAST_CHAPTER = 48;

    /**
     * The frontier is the last consecutively completed *textbook chapter*
     * attested by the cohort's teacher; null = missing, disputed or gapped.
     * A confirmed zero is different from unknown. Never feed a count of live
     * meetings, paid four-meeting blocks, first readings or a guessed cursor.
     * An eligible pupil may preview the next two chapters across a block
     * boundary. "Fully paid" is for this whole course, net of applicable
     * refunds, not an instalment, last block, subscription or promise.
     */
    public static function allows(
        int $chapter,
        ?int $completedThrough,
        bool $isEnrolledPupil,
        bool $isActiveBuhlerCourse,
        bool $isWholeCourseFullyPaid,
        string $approvedMaterialKind,
        bool $hasCurrentPaidShiksha,
    ): bool {
        if (! $isEnrolledPupil || ! $isActiveBuhlerCourse || $chapter < 1 || $chapter > self::LAST_CHAPTER) {
            return false;
        }

        // Teacher keys, completed trees, unknown/unreviewed material are not pupil assets.
        if (! match ($approvedMaterialKind) {
            self::PUPIL_MATERIAL => true,
            self::SHIKSHA_SUPPLEMENT => $hasCurrentPaidShiksha,
            default => false,
        }) {
            return false;
        }

        if ($isWholeCourseFullyPaid) {
            return true;
        }

        return $completedThrough !== null
            && $completedThrough >= 0
            && $completedThrough <= self::LAST_CHAPTER
            && $chapter <= $completedThrough + 2;
    }
}
