<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\Course;
use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Самозапись студента на гостевое место («одно бесплатное занятие на курс»).
 *
 * Правила:
 *  - студент уже покупал курсы школы (см. GuestSeatEligibility) — иначе блок
 *    ему не показывается и прямой POST отклоняется;
 *  - курс должен быть открыт для гостей (`courses.guest_visit_enabled`) и активен;
 *  - занятие ещё не закончилось;
 *  - студент НЕ учится на этом курсе и не может попасть на занятие и так
 *    (своя группа / занятие без группы) — иначе место не нужно;
 *  - право на курс не израсходовано (`per_course_limit`, по умолчанию 1);
 *  - на занятии есть свободные гостевые места (`max_guests_per_session`, 0 = без лимита);
 *  - студент не помечен как неблагонадёжный.
 *
 * Гонки: лок на пользователя сериализует двойной клик/две вкладки — второй
 * вызов увидит уже созданное место и вернёт его (идемпотентно), а не вторую
 * строку. UNIQUE в схеме нет намеренно (см. миграцию).
 */
final class GuestSeatBooker
{
    public function __construct(
        private readonly ScheduleGate $gate,
        private readonly GuestSeatEligibility $eligibility,
    ) {}

    public function book(User $user, Schedule $schedule): ScheduleAccessGrant
    {
        if ($user->isUnreliable()) {
            throw ValidationException::withMessages([
                'guest_seat' => 'Студент помечен как неблагонадёжный — гостевые места недоступны. '
                    .'Снимите флаг в карточке студента, чтобы восстановить привилегии.',
            ]);
        }

        return DB::transaction(function () use ($user, $schedule): ScheduleAccessGrant {
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            /** @var Schedule $fresh */
            $fresh = Schedule::query()->whereKey($schedule->id)->lockForUpdate()->firstOrFail();

            $existing = ScheduleAccessGrant::query()
                ->where('user_id', $user->id)
                ->where('schedule_id', $fresh->id)
                ->active()
                ->first();

            if ($existing) {
                return $existing;
            }

            $this->assertBookable($user, $fresh);

            return ScheduleAccessGrant::create([
                'user_id' => $user->id,
                'schedule_id' => $fresh->id,
                'course_id' => $fresh->course_id,
                'source' => ScheduleAccessGrant::SOURCE_SELF,
                'reason' => null,
                'granted_by' => null,
                'granted_at' => now(),
            ]);
        });
    }

    /**
     * Отменить своё место. Право при этом возвращается (квота считается по
     * неотозванным строкам). После начала занятия отмена запрещена — иначе
     * студент «съедал» бы места, которые уже некому отдать.
     */
    public function cancel(User $user, Schedule $schedule): bool
    {
        $grant = ScheduleAccessGrant::query()
            ->where('user_id', $user->id)
            ->where('schedule_id', $schedule->id)
            ->active()
            ->first();

        if (! $grant) {
            return false;
        }

        if (! $grant->isSelfService()) {
            throw ValidationException::withMessages([
                'guest_seat' => 'Это место выдал куратор — отменить его можно только через него.',
            ]);
        }

        if ($schedule->start !== null && $schedule->start->isPast()) {
            throw ValidationException::withMessages([
                'guest_seat' => 'Занятие уже началось — отменить место нельзя.',
            ]);
        }

        $grant->forceFill([
            'revoked_at' => now(),
            'revoked_by' => $user->id,
        ])->save();

        return true;
    }

    /**
     * @throws ValidationException
     */
    private function assertBookable(User $user, Schedule $schedule): void
    {
        // Блок «Бесплатное знакомство» — привилегия покупавших курсы: прямой
        // POST мимо витрины не должен открывать место тому, кто ещё не платил.
        if (! $this->eligibility->canSelfBook($user)) {
            throw ValidationException::withMessages([
                'guest_seat' => 'Гостевые места доступны студентам, которые уже покупали курсы школы.',
            ]);
        }

        $course = $schedule->course;

        if (! $course instanceof Course) {
            throw ValidationException::withMessages(['guest_seat' => 'У занятия нет курса.']);
        }

        if (! $course->guest_visit_enabled || ! $course->is_active) {
            throw ValidationException::withMessages([
                'guest_seat' => 'Этот курс не открыт для гостевого посещения.',
            ]);
        }

        if (! $this->isNotOver($schedule)) {
            throw ValidationException::withMessages([
                'guest_seat' => 'Занятие уже прошло.',
            ]);
        }

        // Студент уже может попасть на это занятие по своим правам — место не нужно.
        if ($this->gate->canJoin($user, $schedule)) {
            throw ValidationException::withMessages([
                'guest_seat' => 'Это занятие и так доступно вам по вашему курсу.',
            ]);
        }

        // Студент учится на этом курсе (в другой группе потока) — тоже не гость.
        if ($this->isEnrolledInCourse($user, $course)) {
            throw ValidationException::withMessages([
                'guest_seat' => 'Вы уже учитесь на этом курсе.',
            ]);
        }

        $limit = (int) config('cross_course_access.per_course_limit', 1);
        if ($limit > 0 && ScheduleAccessGrant::selfServiceUsedForCourse($user, $course) >= $limit) {
            throw ValidationException::withMessages([
                'guest_seat' => 'Бесплатное посещение этого курса уже использовано.',
            ]);
        }

        // Месячная квота подписки: Standard/2000 — 3 занятия, Top/5000 — 6.
        // Считаются самозаписи ТЕКУЩЕГО месяца; правило «один курс — одно
        // место» выше продолжает действовать.
        $monthlyQuota = $this->eligibility->monthlyQuotaFor($user);
        if ($monthlyQuota > 0
            && ScheduleAccessGrant::selfServiceCountThisMonth($user) >= $monthlyQuota) {
            throw ValidationException::withMessages([
                'guest_seat' => "Месячный лимит открытых уроков исчерпан: {$monthlyQuota} в месяц. Он обновится в начале следующего месяца.",
            ]);
        }

        $capacity = (int) config('cross_course_access.max_guests_per_session', 0);
        if ($capacity > 0) {
            $taken = ScheduleAccessGrant::query()
                ->where('schedule_id', $schedule->id)
                ->active()
                ->count();

            if ($taken >= $capacity) {
                throw ValidationException::withMessages([
                    'guest_seat' => 'На это занятие гостевые места закончились.',
                ]);
            }
        }
    }

    private function isNotOver(Schedule $schedule): bool
    {
        if ($schedule->end !== null) {
            return $schedule->end->isFuture() || $schedule->end->equalTo(now());
        }

        return $schedule->start !== null
            && $schedule->start->copy()->addHours(Schedule::DEFAULT_DURATION_HOURS)->isFuture();
    }

    private function isEnrolledInCourse(User $user, Course $course): bool
    {
        $groupIds = $user->groups()->pluck('groups.id')->all();

        if ($groupIds === []) {
            return false;
        }

        return $course->groups()->whereIn('groups.id', $groupIds)->exists();
    }
}
