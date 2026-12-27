<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

class Schedule extends Model
{
    use HasFactory;

    // H3790 (фаза C): распускание каникульной группы по одобрению Гасунса
    // soft-deletes будущие занятия — обратимо (withTrashed), все выборки
    // через Eloquent (фид/кабинет) отфильтровывают их автоматически.
    use SoftDeletes;

    /**
     * Длительность занятия по умолчанию (часы), когда `end` не задан.
     * Единый источник для isLive(), выборки расписания в кабинете и карточки.
     */
    public const DEFAULT_DURATION_HOURS = 2;

    /**
     * Метка «в чат уже напомнили» (zapisi_reminded_at / group_link_posted_at)
     * относится к ЭТОМУ старту, только если поставлена не раньше чем за столько
     * часов до него. Легальная метка ставится в окне упреждения (максимум в
     * админке — 1440 мин), так что 48 ч — с запасом.
     *
     * Инцидент 04-11-2026 (гр.62, S#1218): строку серии 21.10 временно сделали
     * занятием «на сегодня», по ней ушло напоминание, а потом ее вернули на 4.11
     * правкой в обход модели — метка от 21.10 осталась, и 4.11 обе рассылки
     * молча пропустили занятие. Старая метка теперь считается протухшей.
     */
    public const REMINDER_MARK_FRESH_HOURS = 48;

    /**
     * Запас жизни трекинг-ссылки «Подключиться» после конца занятия и её
     * минимальный срок годности с момента выдачи (H5081: подпись без
     * истечения в чатах живёт вечно и переживает отзыв доступа).
     */
    public const JOIN_LINK_GRACE_MINUTES = 30;

    public const JOIN_LINK_MIN_TTL_MINUTES = 90;

    protected $fillable = [
        'title',
        'description',
        'link',
        'start',
        'end',
        'color',
        'group_id',
        'course_id',
        'is_overview',
        'bot_card_enabled',
        'card_image_path',
        'card_note',
        'stream_links',
        'reminded_at',
        'group_link_posted_at',
        'zapisi_reminded_at',
        'absent_notified_at',
        'zoom_meeting_id',
        'zoom_occurrence_uuid',
        'zoom_join_url',
        'zoom_start_url',
        'zoom_recording_url',
        'zoom_recording_received_at',
    ];

    /**
     * Host start URLs are not a teacher or student field. The schedule edit
     * form fills from the record array, so a visible column would land in the
     * Livewire page state.
     *
     * @var list<string>
     */
    protected $hidden = [
        'zoom_start_url',
        'meeting_start_url',
    ];

    protected $casts = [
        'bot_card_enabled' => 'boolean',
        'stream_links' => 'array',
        'start' => 'datetime',
        'end' => 'datetime',
        'reminded_at' => 'datetime',
        'group_link_posted_at' => 'datetime',
        'zapisi_reminded_at' => 'datetime',
        'absent_notified_at' => 'datetime',
        'zoom_recording_received_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Перенос занятия (смена start) — снимаем отметку о напоминании,
        // чтобы classes:remind-upcoming напомнил студентам заново к новому времени.
        static::updating(function (self $schedule): void {
            if ($schedule->isDirty('start')) {
                // Перенос времени — напоминание, уведомление о пропуске и пост
                // ссылки в чат группы шлём заново к новому времени.
                $schedule->reminded_at = null;
                $schedule->absent_notified_at = null;
                $schedule->group_link_posted_at = null;
                $schedule->zapisi_reminded_at = null;
            }
        });
    }

    /**
     * Занятие, которое ещё можно показывать студенту в кабинете.
     * Архивный курс (`is_active = false`) пропадает из кабинета; занятие без
     * курса остаётся, пока его группа не привязана только к архивным курсам.
     */
    public function scopeVisibleInStudentCabinet(Builder $query): Builder
    {
        return $query->where(function (Builder $outer): void {
            $outer->whereHas('course', fn (Builder $course) => $course->where('is_active', true))
                ->orWhere(function (Builder $unscoped): void {
                    $unscoped->whereNull('course_id')
                        ->where(function (Builder $group): void {
                            $group->whereNull('group_id')
                                ->orWhereDoesntHave('group.courses')
                                ->orWhereHas('group.courses', fn (Builder $course) => $course->where('is_active', true));
                        });
                });
        });
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(WebinarAttendance::class);
    }

    /** Ответы «✅ Я иду» / «Не смогу» на карточку открытого занятия в @samskrte_bot. */
    public function openLessonRsvps(): HasMany
    {
        return $this->hasMany(OpenLessonRsvp::class);
    }

    /** Журнал отправок карточки открытого занятия (стадии announce/morning/zoom). */
    public function openLessonCardSends(): HasMany
    {
        return $this->hasMany(OpenLessonCardSend::class);
    }

    /** Клики по ссылке «Подключиться» (надёжная привязка студентов к занятию). */
    public function joinClicks(): HasMany
    {
        return $this->hasMany(ScheduleJoinClick::class);
    }

    /** Предварительные предупреждения студентов (H2317). */
    public function attendanceNotices(): HasMany
    {
        return $this->hasMany(ScheduleAttendanceNotice::class);
    }

    /**
     * Гостевые места на это занятие: студенты чужих курсов, которым открыт вход
     * в трансляцию (админ вручную или сами в кабинете, «раз на курс»).
     */
    public function accessGrants(): HasMany
    {
        return $this->hasMany(ScheduleAccessGrant::class);
    }

    /**
     * Трекинг-ссылка «Подключиться» для конкретного студента (для бота/напоминаний,
     * где нет сессии): подписанный URL с user id, по которому JoinClassController
     * запишет клик и редиректнет на настоящий Zoom-URL. null, если ссылки занятия нет.
     *
     * Ссылка живёт не вечно (H5081): истечение — по окну занятия (конец + запас),
     * но не меньше JOIN_LINK_MIN_TTL_MINUTES с момента выдачи, чтобы ссылка,
     * выданная прямо перед занятием, не умерла раньше класса. Подпись без
     * срока в чате Telegram живёт бесконечно и переживает отзыв доступа.
     */
    public function trackedJoinUrlFor(User $user, string $source = 'reminder'): ?string
    {
        if (empty($this->link)) {
            return null;
        }

        $classEnd = $this->end ?? $this->start?->copy()->addHours(self::DEFAULT_DURATION_HOURS);
        $expiresAt = ($classEnd !== null ? $classEnd->copy() : now()->copy())
            ->addMinutes(self::JOIN_LINK_GRACE_MINUTES)
            ->max(now()->copy()->addMinutes(self::JOIN_LINK_MIN_TTL_MINUTES));

        return URL::temporarySignedRoute('class.join', $expiresAt, [
            'schedule' => $this->id,
            'u' => $user->id,
            'source' => $source,
        ]);
    }

    /**
     * Умная отдача ссылки: сначала колонка `link`,
     * затем fallback на парсинг из description (для старых записей).
     */
    protected function link(): Attribute
    {
        return Attribute::make(
            get: function (?string $value): ?string {
                if (! empty($value)) {
                    return $value;
                }

                if (empty($this->attributes['description'])) {
                    return null;
                }

                // Ищем первую http(s)-ссылку в описании
                if (preg_match('~https?://[^\s<>"]+~iu', $this->attributes['description'], $matches)) {
                    return $matches[0];
                }

                return null;
            }
        );
    }

    /**
     * Найти занятие, к которому относится событие Zoom, при единой ссылке курса
     * (один meeting_id на все даты). Стратегия:
     *  1) уже привязанный запуск по occurrence uuid;
     *  2) курс по courses.zoom_meeting_id → занятие, в чьё окно попадает время
     *     (иначе ближайшее в пределах ±12ч); привязываем uuid к нему;
     *  3) legacy-фолбэк: занятие с этим meeting_id напрямую (старые ручные встречи).
     *
     * @param  string|\DateTimeInterface|null  $startTime  время запуска/участника
     */
    public static function resolveForZoomEvent(string $meetingId, ?string $occurrenceUuid, $startTime = null): ?self
    {
        if ($occurrenceUuid) {
            $bound = static::where('zoom_occurrence_uuid', $occurrenceUuid)->first();
            if ($bound) {
                return $bound;
            }
        }

        $when = $startTime ? Carbon::parse($startTime) : now();

        $course = $meetingId !== '' ? Course::where('zoom_meeting_id', $meetingId)->first() : null;
        if ($course) {
            $candidates = static::where('course_id', $course->id)->whereNotNull('start')->get();

            // Занятие, в чьё окно [start−30м; конец+30м] попадает время события.
            $match = $candidates->first(function (self $s) use ($when): bool {
                $end = $s->end ?? $s->start->copy()->addHours(self::DEFAULT_DURATION_HOURS);

                return $when->betweenIncluded($s->start->copy()->subMinutes(30), $end->copy()->addMinutes(30));
            });

            // Иначе ближайшее по времени старта в пределах ±12 часов.
            // abs(): в Carbon 3 diffInSeconds знаковый и возвращает float —
            // без модуля фильтр «±12ч» и сортировка «ближайшее» ломаются, а
            // строгий тип int (был для Carbon 2) даёт TypeError на float.
            $match ??= $candidates
                ->filter(fn (self $s): bool => abs($s->start->diffInSeconds($when)) <= 12 * 3600)
                ->sortBy(fn (self $s): float => abs($s->start->diffInSeconds($when)))
                ->first();

            if ($match) {
                if ($occurrenceUuid && ! $match->zoom_occurrence_uuid) {
                    $match->forceFill(['zoom_occurrence_uuid' => $occurrenceUuid])->save();
                }

                return $match;
            }
        }

        return $meetingId !== '' ? static::where('zoom_meeting_id', $meetingId)->first() : null;
    }

    /**
     * Признак, что событие идёт прямо сейчас (нужно для бейджа LIVE).
     */
    /**
     * Метка напоминания стоит и относится к текущему старту (см. REMINDER_MARK_FRESH_HOURS).
     */
    public function hasFreshReminderMark(string $column): bool
    {
        $mark = $this->{$column};
        if ($mark === null) {
            return false;
        }

        if ($this->start === null) {
            return true;
        }

        return Carbon::parse($mark)->gte($this->start->copy()->subHours(self::REMINDER_MARK_FRESH_HOURS));
    }

    /**
     * Метка стоит, но поставлена задолго до текущего старта — осталась от прежней
     * даты строки (перенос в обход модели). Такую метку игнорируем и громко логируем.
     */
    public function hasStaleReminderMark(string $column): bool
    {
        return $this->{$column} !== null && ! $this->hasFreshReminderMark($column);
    }

    public function isLive(): bool
    {
        $now = now();
        $end = $this->end ?? $this->start->copy()->addHours(self::DEFAULT_DURATION_HOURS);

        return $now->between($this->start, $end);
    }

    /** Привязана ли автосозданная Zoom-встреча. */
    public function hasZoomMeeting(): bool
    {
        return ! empty($this->zoom_meeting_id);
    }

    /** Длительность в минутах (по end либо дефолту) — для создания Zoom-встречи. */
    public function durationMinutes(): int
    {
        $end = $this->end ?? $this->start->copy()->addHours(self::DEFAULT_DURATION_HOURS);

        return max(1, $this->start->diffInMinutes($end));
    }
}
