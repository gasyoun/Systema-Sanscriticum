<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * H4328: память свипа полного поста расписания (один ряд на группу).
 *
 * H8890 (MG 13-12-2026): `full_sent_at` — якорь годового счётчика полного
 * поста; `sent_at`/`text_hash` остаются памятью последнего отправленного
 * варианта (полный или «следующие 4»), чтобы неизменённый текст не уходил
 * повторно на вторые сутки.
 */
class SchedulePost extends Model
{
    protected $fillable = [
        'group_id',
        'text_hash',
        'sent_at',
        'full_sent_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'full_sent_at' => 'datetime',
    ];

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }
}
