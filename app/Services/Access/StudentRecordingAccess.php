<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Http\Controllers\StudentController;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonAccessGrant;
use App\Models\User;
use App\Services\Membership\BuhlerMembersOnlyLessons;
use App\Services\Membership\ClubEntitlement;
use App\Services\Membership\PrivateArchiveEligibility;
use App\Services\Membership\RecordingAccessPolicy;

/**
 * То же решение, что у RecordingGateController, без записи телеметрии.
 * Страница урока может быть открыта, а видеозапись — закрыта.
 */
final class StudentRecordingAccess
{
    public function allows(?User $user, Lesson $lesson): bool
    {
        $course = $lesson->course;
        if (! $course instanceof Course) {
            return false;
        }

        if (! filled($lesson->youtube_url) && ! filled($lesson->rutube_url) && ! filled($lesson->video_url)) {
            return false;
        }

        if (! $lesson->isReleasedTo($user)) {
            return false;
        }

        $membersOnly = app(BuhlerMembersOnlyLessons::class);
        if ($membersOnly->contains($lesson) && ($user === null || ! $membersOnly->allowed($user))) {
            return false;
        }

        if ($user === null || ! $user->isAdminLike()) {
            if (! $course->is_active) {
                return false;
            }

            if ($lesson->is_preview && ! $lesson->is_free && ! $course->is_visible) {
                return false;
            }
        }

        $closedPrivateOffer = (bool) config('features.membership_private_archives', false)
            && in_array($course->slug, PrivateArchiveEligibility::privateOfferSlugs(), true);
        $public = ((bool) $lesson->is_free || (bool) $lesson->is_preview)
            && (! $closedPrivateOffer || ($user !== null && $user->isAdminLike()));

        if ($public) {
            return true;
        }

        if ($user === null) {
            return false;
        }

        $hasRecordingGrant = LessonAccessGrant::userCanWatch($user, $lesson)
            || app(GuestSeatRecordings::class)->allows($user, $lesson);
        $club = app(ClubEntitlement::class);
        $clubCovers = $club->coversCourse($user, $course);
        $clubLesson = $club->coversLesson($user, $course, $lesson);

        if (! $hasRecordingGrant && ! $clubCovers && ! $clubLesson && ! $lesson->isVisibleToGroupsOf($user)) {
            return false;
        }

        $unlocked = StaffArchiveAccess::lessonKeys($user)
            ?? StudentController::getUserUnlockedTariffs($user->id, $course->slug);

        if (! $hasRecordingGrant && ! $clubLesson && ! $lesson->isUnlockedBy($unlocked)) {
            return false;
        }

        return app(RecordingAccessPolicy::class)->decide(
            $user,
            $course,
            $lesson,
            $hasRecordingGrant,
            'support_fact_recording',
            false,
        )->allowed;
    }
}
