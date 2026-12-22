<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\RecordingKind;
use App\Models\Lesson;
use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;

/** Самозапись дает доступ только к видео. Посещение эфира и новая квота не нужны. */
final class GuestSeatRecordings
{
    /** @return Collection<int, Lesson> */
    public function forUser(User $user): Collection
    {
        if (! config('features.cross_course_guest_recordings')) {
            return collect();
        }

        return $this->recordings($user)
            ->orderByDesc('s.start')
            ->withCasts(['session_start' => 'datetime'])
            ->get([
                'lessons.id', 'lessons.course_id', 'lessons.title', 's.start as session_start',
                'courses.slug as course_slug', 'courses.title as course_title',
                'lessons.youtube_url', 'lessons.rutube_url', 'lessons.video_url',
            ])->unique('id')->values();
    }

    public function allows(User $user, Lesson $lesson): bool
    {
        return config('features.cross_course_guest_recordings')
            && $this->recordings($user)->whereKey($lesson->id)->exists();
    }

    /** @return Builder<Lesson> */
    private function recordings(User $user): Builder
    {
        $seats = ScheduleAccessGrant::query()->active()
            ->where('user_id', $user->id)
            ->where('source', ScheduleAccessGrant::SOURCE_SELF)
            ->select('schedule_id', 'course_id');

        // Ключ ZoomLessonStore: курс, день начала занятия и группа. Сравниваем
        // даты до перевода времени в часовой пояс студента.
        return Lesson::query()
            ->joinSub($seats, 'seats', 'seats.course_id', '=', 'lessons.course_id')
            ->join('schedules as s', function (JoinClause $join) {
                $join->on('s.id', '=', 'seats.schedule_id')
                    ->on('s.course_id', '=', 'seats.course_id')
                    ->whereRaw('DATE(lessons.lesson_date) = DATE(s.start)');
            })
            ->join('courses', 'courses.id', '=', 'lessons.course_id')
            ->where('courses.is_active', true)
            ->whereNull('s.deleted_at')
            ->where('s.start', '<', now())
            ->where(fn ($q) => $q->where('s.end', '<=', now())
                ->orWhere(fn ($q) => $q->whereNull('s.end')
                    ->where('s.start', '<=', now()->subHours(Schedule::DEFAULT_DURATION_HOURS))))
            ->where('lessons.is_published', true)
            ->where('lessons.recording_kind', RecordingKind::CourseLesson->value)
            ->withRecording()
            ->where(fn ($q) => $q->whereColumn('lessons.group_id', 's.group_id')->orWhereNull('lessons.group_id'))
            // Если у записи нет группы, она должна быть единственным уроком
            // единственного занятия курса за день. Иначе проверяем внутри группы.
            ->whereNotExists(Schedule::query()
                ->whereColumn('schedules.course_id', 's.course_id')
                ->whereColumn('schedules.id', '<>', 's.id')
                ->whereRaw('DATE(schedules.start) = DATE(s.start)')
                ->where(fn ($q) => $q->whereNull('lessons.group_id')->orWhereColumn('schedules.group_id', 's.group_id')))
            ->whereNotExists(fn ($q) => $q->from('lessons as other')
                ->whereColumn('other.course_id', 'lessons.course_id')
                ->whereColumn('other.id', '<>', 'lessons.id')
                ->whereRaw('DATE(other.lesson_date) = DATE(lessons.lesson_date)')
                ->where(fn ($q) => $q->whereNull('lessons.group_id')->orWhereColumn('other.group_id', 'lessons.group_id')));
    }
}
