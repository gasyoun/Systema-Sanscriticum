<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Гостевое место студента на ЖИВОМ занятии чужого курса (H… guest-seats).
 *
 * Два источника: `admin` — менеджер выдал место вручную (обязательна причина,
 * аудит), `self` — студент сам занял место в кабинете в рамках права «одно
 * бесплатное занятие на курс». Активность — по `revoked_at` (NULL = активно) и
 * `expires_at` (NULL = действует до конца занятия; срок берём из `schedules.end`
 * в момент проверки, поэтому перенос занятия грант не сжигает).
 *
 * Сам грант — это НЕ оплата и НЕ доступ к записям курса: он открывает только
 * вход в трансляцию конкретного занятия (см. App\Services\Access\ScheduleGate).
 */
class ScheduleAccessGrant extends Model
{
    use HasFactory;

    /** Место выдал сотрудник (причина обязательна). */
    public const SOURCE_ADMIN = 'admin';

    /** Студент занял место сам в кабинете. */
    public const SOURCE_SELF = 'self';

    protected $fillable = [
        'user_id',
        'schedule_id',
        'course_id',
        'source',
        'reason',
        'granted_by',
        'granted_at',
        'expires_at',
        'revoked_at',
        'revoked_by',
    ];

    protected $casts = [
        'granted_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->whereNull('revoked_at')
            ->where(function (Builder $q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
    }

    public function isActive(): bool
    {
        if ($this->revoked_at !== null) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->isFuture();
    }

    public function isSelfService(): bool
    {
        return $this->source === self::SOURCE_SELF;
    }

    /**
     * Есть ли у пользователя активное гостевое место именно на это занятие.
     * Используется гейтом входа в трансляцию (App\Services\Access\ScheduleGate).
     */
    public static function userHasSeat(User $user, Schedule $schedule): bool
    {
        return self::query()
            ->where('user_id', $user->id)
            ->where('schedule_id', $schedule->id)
            ->active()
            ->exists();
    }

    /**
     * Все занятия, куда пользователь уже занял место (для показа в календаре).
     *
     * @return list<int>
     */
    public static function userActiveScheduleIds(User $user): array
    {
        return self::query()
            ->where('user_id', $user->id)
            ->active()
            ->pluck('schedule_id')
            ->all();
    }

    /**
     * Активные гранты пользователя среди перечисленных занятий, ключ — schedule_id.
     * Один запрос вместо N проверок в шаблоне.
     *
     * @param  list<int>  $scheduleIds
     * @return Collection<int, self>
     */
    public static function userSeatsFor(User $user, array $scheduleIds)
    {
        if ($scheduleIds === []) {
            return collect();
        }

        return self::query()
            ->where('user_id', $user->id)
            ->whereIn('schedule_id', $scheduleIds)
            ->active()
            ->get()
            ->keyBy('schedule_id');
    }

    /**
     * Израсходовано ли право на бесплатное посещение этого курса.
     *
     * Считаем ТОЛЬКО самозапись и только неотозванные строки: отмена места
     * возвращает право, а места, выданные менеджером, квоту не жгут.
     */
    public static function usedSelfServiceForCourse(User $user, Course|int $course): bool
    {
        $courseId = $course instanceof Course ? $course->id : $course;

        return self::query()
            ->where('user_id', $user->id)
            ->where('course_id', $courseId)
            ->where('source', self::SOURCE_SELF)
            ->whereNull('revoked_at')
            ->exists();
    }

    /**
     * Сколько самозаписей пользователь сделал на курс (для счётчика «осталось N»).
     */
    public static function selfServiceUsedForCourse(User $user, Course|int $course): int
    {
        $courseId = $course instanceof Course ? $course->id : $course;

        return self::query()
            ->where('user_id', $user->id)
            ->where('course_id', $courseId)
            ->where('source', self::SOURCE_SELF)
            ->whereNull('revoked_at')
            ->count();
    }

    /**
     * Сколько самозаписей пользователь сделал в ТЕКУЩЕМ календарном месяце —
     * для месячной квоты подписки (Standard/2000 — 3, Top/5000 — 6).
     * Отозванные места не считаются, как и в per-course лимите.
     */
    public static function selfServiceCountThisMonth(User $user): int
    {
        return self::query()
            ->where('user_id', $user->id)
            ->where('source', self::SOURCE_SELF)
            ->whereNull('revoked_at')
            ->where('granted_at', '>=', now()->startOfMonth())
            ->count();
    }
}
