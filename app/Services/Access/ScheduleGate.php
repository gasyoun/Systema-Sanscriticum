<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\User;

/**
 * Единый гейт «может ли человек подключиться к ЭТОМУ живому занятию».
 *
 * Раньше проверка жила только в JoinClassController::canAccess() и знала три
 * основания: сотрудник, занятие без группы, участник группы занятия. Теперь
 * добавлено четвёртое — гостевое место (ScheduleAccessGrant), и гейт вынесен
 * сюда, потому что его спрашивают двое: вход в трансляцию и самозапись в
 * кабинете (нельзя занять место на занятие, куда ты и так ходишь).
 *
 * Семантика прежних трёх оснований сохранена дословно: это важно, потому что
 * гейт защищает платный контент (money-core, H071 #6).
 */
final class ScheduleGate
{
    public function canJoin(User $user, Schedule $schedule): bool
    {
        // Сотрудники (не студенты) — всегда: у студентов роль пустая, у персонала
        // — одна из Roles::* (админ/преподаватель/менеджер/бухгалтер).
        if ($this->staffSeesEveryClass($user)) {
            return true;
        }

        if (! $this->studentCourseIsOpen($schedule)) {
            return false;
        }

        // Общее занятие без группы видно всем авторизованным — поведение не меняем.
        if (blank($schedule->group_id)) {
            return true;
        }

        if ($user->groups()->whereKey($schedule->group_id)->exists()) {
            return true;
        }

        // Гостевое место: студент чужого курса, которому открыли вход на это
        // занятие (менеджер вручную или сам в кабинете «раз на курс»).
        return ScheduleAccessGrant::userHasSeat($user, $schedule);
    }

    public function staffSeesEveryClass(User $user): bool
    {
        return $user->isAdminLike() || $user->isTeacher() || $user->isManager() || $user->isAccountant();
    }

    /**
     * Студенту закрыт вход, когда занятие принадлежит архивному курсу.
     * Занятие без course_id остаётся доступным, пока группа не состоит
     * только из архивных курсов.
     */
    private function studentCourseIsOpen(Schedule $schedule): bool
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
