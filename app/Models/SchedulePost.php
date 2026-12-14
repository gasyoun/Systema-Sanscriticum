<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * H4328: память свипа поста расписания (один ряд на группу).
 *
 * MG 14-12-2026: полное расписание — 2 раза за курс, вехи `start_sent_at`
 * (начало) и `end_sent_at` (ближе к завершению). `schedule_hash` — последняя
 * учтённая версия расписания (полный текст), по нему свип отличает реальную
 * корректировку. `sent_at`/`text_hash` — память последнего отправленного
 * варианта (полный или «следующие 4»), чтобы неизменённый текст не уходил
 * повторно на вторые сутки. `full_sent_at` (H8890) оставлен только для
 * отката миграции, новый код его не читает.
 */
class SchedulePost extends Model
{
    protected $fillable = [
        'group_id',
        'text_hash',
        'schedule_hash',
        'sent_at',
        'full_sent_at',
        'start_sent_at',
        'end_sent_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'full_sent_at' => 'datetime',
        'start_sent_at' => 'datetime',
        'end_sent_at' => 'datetime',
    ];

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }
}
