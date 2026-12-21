<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Отложенное создание урока из Zoom-записи (грамматические группы).
 *
 * n8n складывает сюда готовые данные урока (ссылки уже залиты на YT/Rutube),
 * а название преподаватель досылает ответом боту «Почтальон» — тогда по этому
 * контексту создаётся настоящий Lesson (вместо last_topic из Google-таблицы).
 */
class PendingZoomLesson extends Model
{
    protected $fillable = [
        'course_id',
        'group_id',
        'block_number',
        'lesson_date',
        'youtube_url',
        'rutube_url',
        'duration_seconds',
        'topic',
        'teacher_telegram_id',
    ];

    protected $casts = [
        'lesson_date' => 'date',
        'group_id' => 'integer',
        'block_number' => 'integer',
        'duration_seconds' => 'integer',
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
