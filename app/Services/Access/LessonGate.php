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

/**
 * H3315 — единый гейт «может ли студент смотреть этот урок»: ТА ЖЕ цепочка,
 * что у плеера StudentController::showLesson и H3308 GatedAssetController:
 *
 *   грант на урок / клубное покрытие / видимость по группе курса — основания
 *   ПРОХОДА мимо группового фильтра; бесплатный/оплаченный (is_free /
 *   is_preview / isUnlockedBy) — отдельное ИЗ ТЕХ ЖЕ оснований условие
 *   (грант обходит и его).
 *
 * Один источник правды для выдачи закрытых ассетов и API-записи телеметрии
 * (heartbeat watch-time): раньше цепочка копировалась в каждом контроллере,
 * и API-путь мог записать активность по уроку, который студент смотреть не может.
 */
final class LessonGate
{
    /**
     * Дословная семантика плеера: «видимость» И «открыт/оплачен» должны
     * выполняться ОБЕ; персональный грант закрывает обе сразу. Персоналу с
     * доступом к архиву ({@see StaffArchiveAccess}) открыты обе.
     */
    public function canWatch(User $user, Lesson $lesson): bool
    {
        $course = $lesson->course;

        // Осиротевший урок (без курса) смотреть нельзя — консервативно.
        if (! ($course instanceof Course)) {
            return false;
        }

        // Выключенный курс архивирован: страница курса уже 404, прямые
        // ссылки на урок и закрытые файлы не должны это обходить.
        if (! $course->is_active) {
            return false;
        }

        // Черновик не отдаём студенту даже при оплате, гранте или is_free.
        if (! $lesson->isReleasedTo($user)) {
            return false;
        }

        // Конспекты Бюлера XXX/XXXI — отдельный платный материал. Купленный
        // блок, грант и is_free не открывают их без «Шикши»/«Ария»; персонал
        // из Roles::staff() проходит, как на странице урока.
        $membersOnly = app(BuhlerMembersOnlyLessons::class);
        if ($membersOnly->contains($lesson) && ! $membersOnly->allowed($user)) {
            return false;
        }

        $hasLessonGrant = LessonAccessGrant::userCanWatch($user, $lesson);
        $club = app(ClubEntitlement::class);
        $clubCovers = $club->coversCourse($user, $course);
        $clubLesson = $club->coversLesson($user, $course, $lesson);

        $visible = $hasLessonGrant || $clubCovers || $clubLesson || $lesson->isVisibleToGroupsOf($user);
        if (! $visible) {
            return false;
        }

        // Гейт просмотра, а не платёжная правда: персоналу подставляется ключ
        // архивного доступа, остальным — оплаченные тарифы.
        $ownedKeys = StaffArchiveAccess::lessonKeys($user)
            ?? StudentController::getUserUnlockedTariffs($user->id, $course->slug);

        return (bool) $lesson->is_free
            || $hasLessonGrant
            || $club->unlocksLesson($user, $course, $lesson)
            || $lesson->isUnlockedBy($ownedKeys);
    }
}
