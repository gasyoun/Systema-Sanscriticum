<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\RecordingKind;
use App\Http\Controllers\StudentController;
use App\Models\Lesson;
use App\Models\LessonAccessGrant;
use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\User;
use App\Services\Membership\RecordingAccessPolicy;
use App\Support\KinescopePilot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Самозапись дает доступ только к видео. Посещение эфира и новая квота не нужны. */
final class GuestSeatRecordings
{
    /** @return Collection<int, object{title: string, course: string, start: Carbon, players: array<string, string>}> */
    public function forUser(User $user): Collection
    {
        if (! config('features.cross_course_guest_recordings')) {
            return collect();
        }

        $lessons = $this->recordings($user, [ScheduleAccessGrant::SOURCE_SELF, ScheduleAccessGrant::SOURCE_ADMIN])
            ->orderByDesc('s.start')
            ->withCasts(['session_start' => 'datetime'])
            ->get([
                'lessons.id', 'lessons.course_id', 'lessons.title', 's.start as session_start',
                'seats.source as seat_source', 'lessons.group_id', 'lessons.block_number', 'lessons.block_half',
                'lessons.is_free', 'lessons.is_preview', 'lessons.is_published', 'lessons.recording_kind',
                'courses.slug as course_slug', 'courses.title as course_title',
                'lessons.youtube_url', 'lessons.rutube_url', 'lessons.video_url',
            ]);

        // Место от сотрудника само по себе открывает только эфир. В списке
        // показываем его видео, если оно и без места доступно в обычном плеере.
        $lessons->where('seat_source', ScheduleAccessGrant::SOURCE_ADMIN)->load('course');
        $visible = $lessons->filter(fn (Lesson $lesson) => $lesson->seat_source === ScheduleAccessGrant::SOURCE_SELF
            || $this->alreadyWatchable($user, $lesson));

        // В представление передаем только адреса ворот, не ссылки на закрытые видео.
        $cards = collect();
        foreach ($visible->unique('id') as $lesson) {
            $players = $this->players($lesson);
            if ($players !== []) {
                $cards->push((object) [
                    'title' => $lesson->title,
                    'course' => $lesson->course_title,
                    'start' => $lesson->session_start,
                    'players' => $players,
                ]);
            }
        }

        return $cards;
    }

    public function allows(User $user, Lesson $lesson): bool
    {
        return config('features.cross_course_guest_recordings')
            && $this->recordings($user, [ScheduleAccessGrant::SOURCE_SELF])->whereKey($lesson->id)->exists();
    }

    private function alreadyWatchable(User $user, Lesson $lesson): bool
    {
        if ($lesson->is_free || $lesson->is_preview) {
            return true;
        }

        // Показ карточки не является попыткой просмотра для статистики членства.
        return app(LessonGate::class)->canWatch($user, $lesson)
            && app(RecordingAccessPolicy::class)->decide(
                $user, $lesson->course, $lesson, LessonAccessGrant::userCanWatch($user, $lesson),
                recordVerdict: false,
            )->allowed;
    }

    /** @return array<string, string> Название плеера => адрес внутри кабинета. */
    private function players(Lesson $lesson): array
    {
        $available = array_filter([
            'kinescope' => KinescopePilot::embedForLesson($lesson, (int) $lesson->course_id) ? 'Kinescope' : null,
            'rutube' => StudentController::parseVideoId($lesson->rutube_url, 'rutube') ? 'RuTube' : null,
            'youtube' => StudentController::parseVideoId($lesson->youtube_url, 'youtube') ? 'YouTube' : null,
            'vk' => StudentController::parseVideoId($lesson->video_url, 'vk') ? 'VK Видео' : null,
        ]);
        if ($available === [] && str_starts_with((string) $lesson->video_url, 'https://')
            && filter_var($lesson->video_url, FILTER_VALIDATE_URL)) {
            $available['video'] = 'Видео';
        }

        $urls = [];
        foreach ($available as $key => $label) {
            $urls[$label] = route('student.recording.gate', [$lesson->course_slug, $lesson->id, $key]);
        }

        return $urls;
    }

    /**
     * @param  list<string>  $sources
     * @return Builder<Lesson>
     */
    private function recordings(User $user, array $sources): Builder
    {
        $seats = ScheduleAccessGrant::query()->active()
            ->where('user_id', $user->id)
            ->whereIn('source', $sources)
            ->select('schedule_id', 'course_id', 'source');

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
            ->whereNotNull('s.group_id')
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
