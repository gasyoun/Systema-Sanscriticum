<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Выдача гостевого места сотрудником (админка → карточка студента).
 *
 * Отличия от самозаписи:
 *  - квота «одно занятие на курс» не проверяется — менеджер решает сам;
 *  - флаг курса `guest_visit_enabled` не требуется — это ручное исключение;
 *  - причина обязательна (аудит: кто, кому, почему);
 *  - уведомления студенту НЕ отправляются (решение владельца продукта:
 *    гостю ничего не рассылаем, он видит место в кабинете).
 *
 * Поэтому ConditionalAccessGranter не переиспользуем: он шлёт письмо/телеграм,
 * и «тихую» выдачу им сделать нельзя.
 */
final class GuestSeatAdminGranter
{
    public function grant(User $student, Schedule $schedule, User $by, string $reason): ScheduleAccessGrant
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'Укажите причину — она нужна для аудита выдачи.',
            ]);
        }

        return DB::transaction(function () use ($student, $schedule, $by, $reason): ScheduleAccessGrant {
            User::query()->whereKey($student->id)->lockForUpdate()->first();

            $existing = ScheduleAccessGrant::query()
                ->where('user_id', $student->id)
                ->where('schedule_id', $schedule->id)
                ->active()
                ->first();

            if ($existing) {
                return $existing;
            }

            return ScheduleAccessGrant::create([
                'user_id' => $student->id,
                'schedule_id' => $schedule->id,
                'course_id' => $schedule->course_id,
                'source' => ScheduleAccessGrant::SOURCE_ADMIN,
                'reason' => $reason,
                'granted_by' => $by->id,
                'granted_at' => now(),
            ]);
        });
    }

    public function revoke(ScheduleAccessGrant $grant, User $by): void
    {
        if ($grant->revoked_at !== null) {
            return;
        }

        $grant->forceFill([
            'revoked_at' => now(),
            'revoked_by' => $by->id,
        ])->save();
    }
}
