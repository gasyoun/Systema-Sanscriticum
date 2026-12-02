<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Подтверждение расписания преподавателем (пилот, MG 01-12-2026).
 *
 * Одна строка на «событие» с версией расписания: черновик, отправленный
 * преподавателю в личку (status=draft), подтверждение (confirmed) или отказ
 * с намерением править (declined). Версия задана хешем полного текста поста —
 * любое изменение расписания даёт новый хеш и обесценивает прежнюю строку.
 */
class ScheduleConfirmation extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_DECLINED = 'declined';

    protected $fillable = [
        'group_id',
        'teacher_id',
        'actor_telegram_id',
        'schedule_text_hash',
        'status',
        'draft_chat_id',
        'draft_message_id',
        'confirmed_at',
        'declined_at',
    ];

    protected $casts = [
        'draft_message_id' => 'integer',
        'confirmed_at' => 'datetime',
        'declined_at' => 'datetime',
    ];

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }
}
