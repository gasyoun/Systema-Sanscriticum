<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\RecallPrompt;
use App\Services\Recall\RecallPilot;
use App\Services\Recall\RecallPilotReport;
use App\Support\CourseCohortEntitlement;
use App\Support\CourseReadingPacks;
use App\Support\RoleGate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

/**
 * H8792 — the one-week learner recall pilot on the existing authenticated reader.
 *
 * Two audiences, two gates, no shared surface:
 *
 *  - LEARNER (`index`, `submit`): the same course entitlement the reader uses,
 *    plus the recall pilot's own course switch. Every query is scoped to the
 *    acting learner's user_id, and a prompt id from another learner's session
 *    is a 404 — never a read.
 *  - TEACHER (`review`, `score`): admin-like staff (RoleGate::seesTeacherSurfaces)
 *    or the course's OWN teacher. A teacher scores the passage meaning; they
 *    never edit the learner's text.
 *
 * The report is computed by App\Services\Recall\RecallPilotReport from rows; this
 * controller only projects it into the review page.
 */
class RecallPilotController extends Controller
{
    public function index(Request $request, string $course): View
    {
        $this->authorizeLearner($request, $course);
        $user = $request->user();
        $pilot = app(RecallPilot::class);

        return view('student.recall-index', [
            'course' => $course,
            'courseTitle' => CourseReadingPacks::courseTitle($course),
            'due' => $pilot->dueFor($user, $course)->map(fn (RecallPrompt $p): array => $this->present($p)),
            'upcoming' => $pilot->upcomingFor($user, $course)->map(fn (RecallPrompt $p): array => $this->present($p)),
            'answered' => $pilot->answeredFor($user, $course)->map(fn (RecallPrompt $p): array => $this->present($p)),
            'dueDays' => RecallPilot::dueDays(),
            'status' => session('recall_status'),
        ]);
    }

    public function submit(Request $request, string $course, RecallPrompt $prompt): RedirectResponse
    {
        $this->authorizeLearner($request, $course);
        $this->authorizeOwnPrompt($request, $prompt, $course);

        $validated = $request->validate([
            'answer' => ['required', 'string', 'max:'.(int) config('recall_pilot.answer_max_chars', 2000)],
        ]);

        $status = app(RecallPilot::class)->submitFirstAnswer(
            user: $request->user(),
            prompt: $prompt,
            answer: (string) $validated['answer'],
        );

        return redirect()
            ->route('student.recall.index', $course)
            ->with('recall_status', $status);
    }

    public function review(Request $request, string $course): View
    {
        $this->authorizeTeacher($request, $course);

        $queue = app(RecallPilot::class)->reviewQueue($course);

        return view('student.recall-review', [
            'course' => $course,
            'courseTitle' => CourseReadingPacks::courseTitle($course),
            'report' => app(RecallPilotReport::class)->forCourse($course),
            'unscored' => $queue['unscored']->map(fn (RecallPrompt $p): array => $this->present($p)),
            'scored' => $queue['scored']->map(fn (RecallPrompt $p): array => $this->present($p)),
            'status' => session('recall_review_status'),
        ]);
    }

    public function score(Request $request, string $course, RecallPrompt $prompt): RedirectResponse
    {
        $this->authorizeTeacher($request, $course);
        abort_unless($prompt->course === $course, 404);

        $validated = $request->validate([
            'verdict' => ['required', 'in:'.RecallPrompt::SCORE_CORRECT.','.RecallPrompt::SCORE_INCORRECT],
        ]);

        $stored = app(RecallPilot::class)->score(
            teacher: $request->user(),
            prompt: $prompt,
            verdict: (string) $validated['verdict'],
        );

        return back()->with('recall_review_status', $stored ? 'scored' : 'not_scorable');
    }

    /**
     * The learner's own prompt, presented with the pinned sentence it came from.
     * If the pack or the position no longer resolves, the prompt still renders
     * from its stored snapshot — never a 500 for a learner mid-check.
     *
     * @return array{prompt:RecallPrompt,sentence:?array,view_sentence:bool}
     */
    private function present(RecallPrompt $prompt): array
    {
        $prompt->loadMissing('user');

        $sentence = null;
        try {
            $pack = CourseReadingPacks::read($prompt->pack_slug);
            $candidate = $pack['sentences'][$prompt->sentence_index] ?? null;
            if (is_array($candidate)) {
                $sentence = $candidate;
            }
        } catch (RuntimeException) {
            // Feed moved: keep the stored snapshot rather than break the check.
        }

        return [
            'prompt' => $prompt,
            'sentence' => $sentence,
            'view_sentence' => $sentence !== null
                && isset($sentence['tokens'][$prompt->token_index]),
        ];
    }

    private function authorizeLearner(Request $request, string $course): void
    {
        abort_unless(RecallPilot::enabledFor($course), 404);
        abort_unless(CourseCohortEntitlement::hasEntitlement($request->user(), $course), 404);
    }

    private function authorizeOwnPrompt(Request $request, RecallPrompt $prompt, string $course): void
    {
        abort_unless((int) $prompt->user_id === (int) $request->user()->id, 404);
        abort_unless($prompt->course === $course, 404);
    }

    /**
     * Staff see every course; a teacher sees only the course they teach. Both
     * need the pilot switch on, so the review surface 404s with the rest of the
     * pilot rather than lingering as a dead page.
     */
    private function authorizeTeacher(Request $request, string $course): void
    {
        abort_unless(RecallPilot::enabledFor($course), 404);

        $courseModel = CourseCohortEntitlement::course($course);
        abort_if($courseModel === null, 404);

        $user = $request->user();
        $isCourseTeacher = $user !== null
            && $user->isTeacher()
            && $courseModel->teacher_id !== null
            && (int) $user->teacher_id === (int) $courseModel->teacher_id;

        abort_unless(RoleGate::seesTeacherSurfaces($user) || $isCourseTeacher, 403);
    }
}
