<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class BuhlerCohortReleaseState extends Model
{
    public const EDITION = 'buhler-ru-1923';

    public const MAX_CHAPTER = 48;

    protected $fillable = [
        'course_id', 'group_id', 'live_course_id', 'live_group_id', 'edition_key', 'last_completed_chapter',
        'generation', 'enabled', 'confirmed_at', 'evidence_ref', 'actor_id',
    ];

    protected $casts = [
        'course_id' => 'integer',
        'group_id' => 'integer',
        'live_course_id' => 'integer',
        'live_group_id' => 'integer',
        'last_completed_chapter' => 'integer',
        'generation' => 'integer',
        'enabled' => 'boolean',
        'confirmed_at' => 'immutable_datetime',
        'actor_id' => 'integer',
    ];

    protected static function booted(): void
    {
        self::updating(fn () => throw new LogicException('Bühler release records are append-only.'));
        self::deleting(fn () => throw new LogicException('Bühler release records are append-only.'));
    }
}
