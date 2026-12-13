<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Журнал запусков мини-приложения (см. план мини-приложения data.md §2.1).
 * Аналитика без ПД: platform + внешний числовой id + исход + sha256(ip).
 * Хранение ограничено prune-командой `miniapp:prune-launches`.
 */
class MiniAppLaunch extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'platform',
        'external_id',
        'user_id',
        'outcome',
        'ip_hash',
        'created_at',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
