<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Голос зарегистрированного ученика за строку списка ожидания (1 с юзера на строку). */
class WaitlistVote extends Model
{
    use HasFactory;

    /**
     * Пожелание времени слота (H4206): ключ → подпись наружу.
     *
     * `any` — отдельный вариант «Любое время» (MG 14-12-2026: «считай любое
     * время как отдельный вариант»): это осознанный выбор «мне всё равно», а не
     * отсутствие пожелания (null = пропустил шаг / не указал). Куратору и в
     * /zhdun-stats они видны по-разному.
     */
    public const SLOT_PREFERENCES = [
        'morning' => 'Утром (до ~11:00)',
        'day' => 'Днём',
        'evening' => 'Вечером',
        'any' => 'Любое время',
    ];

    protected $fillable = [
        'course_waitlist_item_id',
        'user_id',
        'slot_preference',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(CourseWaitlistItem::class, 'course_waitlist_item_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
