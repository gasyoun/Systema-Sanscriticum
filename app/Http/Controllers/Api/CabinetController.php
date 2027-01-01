<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\StudentController;
use App\Models\Course;
use App\Models\LessonAccessGrant;
use App\Models\User;
use App\Services\Access\StaffArchiveAccess;
use App\Services\Membership\BuhlerMembersOnlyLessons;
use App\Services\Membership\ClubEntitlement;
use App\Services\Membership\RecordingAccessPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only эндпоинты кабинета для мобильного приложения. Доступ — те же
 * правила, что и в вебе (группы + оплаченные тарифы + разовые grant'ы).
 */
class CabinetController extends Controller
{
    /** Курсы студента с прогрессом прохождения. */
    public function courses(Request $request): JsonResponse
    {
        $user = $request->user();

        $courses = Course::query()
            ->openInCabinet($user)
            ->get();

        $completedIds = $user->completedLessons()->pluck('lessons.id');
        $membersOnly = app(BuhlerMembersOnlyLessons::class);

        $payload = $courses->map(function (Course $course) use ($completedIds, $membersOnly, $user): array {
            $lessonIds = $membersOnly->filter(
                $this->visibleLessonsQuery($course, $user)->get(['id', 'title', 'course_id', 'group_id', 'is_published']),
                $user,
            )->pluck('id');
            $total = $lessonIds->count();
            $completed = $lessonIds->intersect($completedIds)->count();

            return [
                'id' => $course->id,
                'slug' => $course->slug,
                'title' => $course->title,
                'lessons_total' => $total,
                'lessons_completed' => $completed,
                'percent' => $total > 0 ? (int) round($completed / $total * 100) : 0,
            ];
        })->values();

        return response()->json(['courses' => $payload]);
    }

    /** Уроки курса с пометками «пройден» и «закрыт». */
    public function lessons(Request $request, string $slug): JsonResponse
    {
        $user = $request->user();
        $groupIds = $user->groups->pluck('id');

        // H2644: клуб — второе основание открыть курс, наравне с группой.
        // Персоналу с доступом к архиву курс открыт без группы (StaffArchiveAccess).
        $club = app(ClubEntitlement::class);

        $course = Course::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->when(! StaffArchiveAccess::allows($user), fn ($q) => $q->where(fn ($qq) => $qq
                ->whereHas('groups', fn ($g) => $g->whereIn('groups.id', $groupIds))
                ->orWhere(fn ($c) => $club->allows($user, 'recordings')
                    ? $c->where('club_included', true)
                    : $c->whereRaw('1 = 0'))))
            ->firstOrFail();

        $lessons = app(BuhlerMembersOnlyLessons::class)->filter(
            $this->visibleLessonsQuery($course, $user)->orderBy('sort_order')->orderBy('created_at')->get(),
            $user,
        );

        // H4396: единый доступ-лист (StudentController::getUserUnlockedTariffs)
        // вместо локальной копии запроса — expiry-предикат conditional-ключей
        // применяется и здесь (audit 06-08 spec 5 / census §C.1; spec 14 dedupe —
        // наименьший корректный срез). Персоналу с доступом к архиву подставляется
        // ключ StaffArchiveAccess — тот же, что в LessonGate.
        $unlockedTariffs = StaffArchiveAccess::lessonKeys($user)
            ?? StudentController::getUserUnlockedTariffs($user->id, $course->slug);
        $grantedLessonIds = LessonAccessGrant::userGrantedLessonIds($user, (int) $course->id);
        $completedIds = $user->completedLessons()->pluck('lessons.id')->all();
        $recordings = app(RecordingAccessPolicy::class);

        $payload = $lessons->map(function ($lesson) use ($user, $course, $club, $recordings, $unlockedTariffs, $grantedLessonIds, $completedIds): array {
            $unlocked = $lesson->is_free
                || in_array($lesson->id, $grantedLessonIds, true)
                || $lesson->isUnlockedBy($unlockedTariffs)
                || $club->coversLesson($user, $course, $lesson);

            $recording = $recordings->decide(
                $user,
                $course,
                $lesson,
                in_array($lesson->id, $grantedLessonIds, true),
                'api_recording',
            );

            return [
                'id' => $lesson->id,
                'title' => $lesson->title,
                'is_free' => (bool) $lesson->is_free,
                'is_completed' => in_array($lesson->id, $completedIds, true),
                'locked' => ! $unlocked,
                'recording_locked' => ! $recording->allowed,
                'recording_mode' => $recording->mode,
            ];
        })->values();

        return response()->json([
            'course' => ['slug' => $course->slug, 'title' => $course->title],
            'lessons' => $payload,
        ]);
    }

    /**
     * Lessons the student may see in this course, shared by the lesson list and progress counters.
     */
    private function visibleLessonsQuery(Course $course, User $user)
    {
        $query = $course->lessons()->releasedTo($user);
        if (! app(ClubEntitlement::class)->coversCourse($user, $course)) {
            $query->forUserGroups($user);
        }

        return $query;
    }
}
