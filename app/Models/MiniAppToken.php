<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Запасная сессия мини-приложения (см. план мини-приложения data.md §2.2).
 * Хранится только sha256 токена; выдаётся после проверенной подписи запуска.
 */
class MiniAppToken extends Model
{
    protected $fillable = [
        'user_id',
        'platform',
        'token_hash',
        'expires_at',
        'last_used_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
