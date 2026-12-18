<?php

use App\Models\Group;
use App\Models\SchedulePost;
use App\Services\Schedule\FullSchedulePost;
use Illuminate\Database\Migrations\Migration;

/**
 * schedule_posts.schedule_hash до этого считался по telegramHtml(): там есть
 * строка «Прошло занятий: N…» и скрыты прошедшие занятия, поэтому хэш менялся
 * сам собой каждую неделю и свип принимал это за корректировку расписания.
 * Пересчитываем сохранённые хэши по время-независимой версии (полный текст
 * расписания), чтобы выкат не вызвал разовый короткий пост ни одной группе.
 */
return new class extends Migration
{
    public function up(): void
    {
        $groupIds = SchedulePost::query()->pluck('group_id')->unique();

        foreach (Group::query()->whereIn('id', $groupIds)->get() as $group) {
            $course = $group->courses()->first();
            $multi = $course !== null && $course->groups()->count() > 1;
            $post = FullSchedulePost::forGroup($group, $multi);

            if ($post === null) {
                continue;
            }

            SchedulePost::query()
                ->where('group_id', $group->id)
                ->update(['schedule_hash' => $post->scheduleVersionHash()]);
        }
    }

    public function down(): void
    {
        // Старые хэши зависели от момента прошлой отправки и не восстановимы.
    }
};
