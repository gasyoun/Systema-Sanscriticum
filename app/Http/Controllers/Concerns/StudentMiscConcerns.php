<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Announcement;
use App\Models\Lesson;
use App\Services\Access\GuestSeatRecordings;
use App\Services\Membership\ClubEntitlement;
use App\Services\Membership\LadderV2;

/**
 * Domain-scoped concern for StudentController — extracted by H4978 split
 * (recovered under H5245 PR-sweep). Implementations are main's current bodies.
 */
trait StudentMiscConcerns
{
    /**
     * Раздел «Записи открытых уроков / вебинары» — доступен любому залогиненному студенту.
     * Показывает все уроки с is_free=true (независимо от покупок и групп).
     */
    public function openLessons()
    {
        $lessons = Lesson::free()
            ->where('is_published', true)
            ->whereHas('course', fn ($course) => $course->where('is_active', true))
            ->with('course:id,title,slug')
            ->orderByDesc('lesson_date')
            ->orderByDesc('id')
            ->get(['id', 'course_id', 'lesson_date', 'title', 'topic']);

        $guestRecordings = app(GuestSeatRecordings::class)->forUser(auth()->user());

        return view('student.open-lessons', compact('lessons', 'guestRecordings'));
    }

    /**
     * H1680 — Wave 2: cabinet skill-drill strip. Links out to the existing
     * free /lila drills, DISTINCT from the FSRS review loop at /dvaram/koloda —
     * short single-item practice, no spaced-repetition scheduling here.
     * Static curated list (the drills themselves live in public/lila/, not
     * in the DB) — matches the "not FSRS" scope of this handoff.
     */
    public function skillDrills()
    {
        // С 01-12 стандартные упражнения — часть «Оптимального».
        // Вместо 403 — страница апгрейда (ADR-0018 п.7).
        if (app(LadderV2::class)->active()
            && ! app(ClubEntitlement::class)->allows(auth()->user(), 'standard_exercises')) {
            return redirect()->route('membership.upgrade', ['from' => 'exercises']);
        }

        $drills = [
            ['family' => 'sort', 'label' => 'Гласные: долгие и краткие', 'url' => '/lila/sort/vowel-length/'],
            ['family' => 'match', 'label' => 'IAST ↔ кириллица', 'url' => '/lila/match/iast-cyrillic/'],
            ['family' => 'match', 'label' => 'Кочергина, урок 1', 'url' => '/lila/match/kochergina-l1/'],
            ['family' => 'roots', 'label' => 'Корни: топ-25', 'url' => '/lila/roots/top-25/'],
            ['family' => 'ligatures', 'label' => 'Лигатуры: топ-10', 'url' => '/lila/ligatures/top-10/'],
            ['family' => 'cloze', 'label' => 'Ранг корня: клоуз', 'url' => '/lila/cloze/root-rank/'],
        ];

        return view('student.skill-drills', compact('drills'));
    }

    public function messages()
    {
        $user = auth()->user();

        // Добавили круглые скобки () и явно указали таблицу, чтобы избежать конфликтов!
        $userGroupIds = $user->groups()->pluck('groups.id')->toArray();

        $messages = Announcement::where('is_published', true)
            ->orderBy('created_at', 'desc')
            ->get()
            ->filter(function ($announcement) use ($userGroupIds) {
                if (empty($announcement->target_groups)) {
                    return true;
                }

                return count(array_intersect($announcement->target_groups, $userGroupIds)) > 0;
            });

        return view('student.messages', compact('messages'));
    }
}
