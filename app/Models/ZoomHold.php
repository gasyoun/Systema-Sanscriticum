<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Отложенный Zoom-вебхук (грамматические группы): n8n до заливки спрашивает у
 * преподавателя название занятия и хранит здесь исходный payload. По ответу
 * препода Laravel перезапускает n8n с этим payload + lesson_name.
 */
class ZoomHold extends Model
{
    protected $fillable = [
        'course_id',
        'group_id',
        'meeting_id',
        'teacher_telegram_id',
        'raw_payload',
    ];

    protected $casts = [
        'group_id' => 'integer',
        'raw_payload' => 'array',
    ];

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function group()
    {
        return $this->belongsTo(Group::class);
    }
}
