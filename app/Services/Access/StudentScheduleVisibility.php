<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\Schedule;

/**
 * Студенту закрыты занятия архивного курса (`courses.is_active = false`).
 * Занятие без курса остаётся открытым, пока его группа не состоит только
 * из архивных курсов.
 */
final class StudentScheduleVisibility
{
    public static function courseOpen(Schedule $schedule): bool
    {
        if ($schedule->course_id !== null) {
            $schedule->loadMissing('course');

            return (bool) $schedule->course?->is_active;
        }

        if ($schedule->group_id === null) {
            return true;
        }

        $schedule->loadMissing('group');
        if ($schedule->group === null || ! $schedule->group->courses()->exists()) {
            return true;
        }

        return $schedule->group->courses()->where('courses.is_active', true)->exists();
    }
}
