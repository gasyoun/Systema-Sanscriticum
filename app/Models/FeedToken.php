<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Отзывной токен персонального iCal/webcal-фида (Google Calendar Phase 1).
 */
class FeedToken extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'token',
        'revoked_at',
    ];

    protected $hidden = [
        'token',
        'token_hash',
    ];

    protected $casts = [
        'token' => 'encrypted',
        'revoked_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (FeedToken $feedToken): void {
            if ($feedToken->isDirty('token') && is_string($feedToken->token) && $feedToken->token !== '') {
                $feedToken->token_hash = hash('sha256', $feedToken->token);
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public static function generate(): string
    {
        return Str::random(48);
    }

    /**
     * Активный токен этого пользователя, совпавший с предъявленным значением.
     * Битый шифр и чужой хеш дают тот же отказ, что и неизвестный токен.
     */
    public static function findActive(User $user, string $presented): ?self
    {
        if ($presented === '') {
            return null;
        }

        $row = $user->feedTokens()
            ->whereNull('revoked_at')
            ->where('token_hash', hash('sha256', $presented))
            ->first();

        if ($row === null) {
            return null;
        }

        try {
            $plain = $row->token;
        } catch (DecryptException) {
            return null;
        }

        if (! is_string($plain) || strlen($plain) !== strlen($presented) || ! hash_equals($plain, $presented)) {
            return null;
        }

        return $row;
    }
}
