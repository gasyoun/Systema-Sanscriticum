<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ActivityEvent;
use App\Services\Activity\ActivityTracker;
use App\Services\Reading\ReadingWordCollector;
use App\Services\Recall\RecallPilot;
use App\Support\CourseCohortEntitlement;
use App\Support\CourseReadingPacks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * H2168 — per-COURSE reading packs, split out of ReadingPackController under H8792
 * when the recall pilot pushed that file over the 20 kB token gate.
 *
 * The gate is unchanged and is the single entry point for every action here:
 * CourseCohortEntitlement::hasEntitlement($user, $course) — each course's own
 * `cohort_courses.<slug>.enabled` switch (default OFF) plus a real non-deposit/
 * non-trial paid payment for THAT course. A Nala student therefore 404s on the
 * Subhāṣita reader and vice versa, and an unknown/pack-less course 404s before any
 * file is touched.
 *
 * H8792 adds the pilot half for the course(s) listed in config/recall_pilot.php:
 * the tap-token save button, a `recall.reader` event for the baseline's reader
 * denominator, and the save route that also schedules the one-week prompt. Every
 * other course page stays byte-identical to H2168's read-only reader.
 */
class CourseReadingPackController extends Controller
{
    public function courseIndex(Request $request, string $course): View
    {
        $this->authorizeCourseReader($request, $course);

        $slugs = CourseReadingPacks::packSlugs($course);
        abort_if($slugs === [], 404);

        $packs = [];
        foreach ($slugs as $position => $slug) {
            $pack = CourseReadingPacks::read($slug);
            // Narrative position, 1-based — the durable half of the sequential
            // decision (see CourseReadingPacks' docblock). Not a lock.
            $pack['position'] = $position + 1;
            $packs[] = $pack;
        }

        return view('student.reading-course-index', [
            'course' => $course,
            'courseTitle' => CourseReadingPacks::courseTitle($course),
            'packs' => $packs,
        ]);
    }

    /** H2168 — one pack of one course. Render-only unless H8792 runs the recall pilot on it. */
    public function coursePack(Request $request, string $course, string $slug): View
    {
        $this->authorizeCourseReader($request, $course);

        // Never resolve an arbitrary slug from the URL into a path: only packs THIS
        // course offers are readable, so both traversal and cross-course reads 404.
        abort_unless(CourseReadingPacks::offers($course, $slug), 404);

        $pack = CourseReadingPacks::read($slug);
        $recallEnabled = RecallPilot::enabledFor($course);

        if ($recallEnabled) {
            // Reader denominator for the baseline: "read the passage" is the page
            // open, not a word tap. Fire-and-forget, like H2107's lookup event.
            app(ActivityTracker::class)->logEvent(
                user: $request->user(),
                session: null,
                type: ActivityEvent::TYPE_RECALL_READER,
                data: [
                    'course' => $course,
                    'pack' => (string) ($pack['slug'] ?? $slug),
                ],
                request: $request,
            );
        }

        return view('student.reading-course-pack', [
            'course' => $course,
            'courseTitle' => CourseReadingPacks::courseTitle($course),
            'pack' => $pack,
            // H965's advisory difficulty score and its "graded reading" list are a
            // PUBLIC-DEMO feature and stay there: the list is kosha's cross-corpus
            // ranking, and its own caption ("only the text above is wired up") is
            // simply false on a course page that offers three. The partial guards
            // both blocks, so a course page is a pure reader.
            'difficulty' => null,
            'rankedPacks' => [],
            // H8792 — the pilot course gets the tap-token save half H2168 withheld,
            // but only that course: every other course page stays read-only.
            'srsAdd' => $recallEnabled,
            'srsAddAction' => $recallEnabled
                ? route('student.reading.course.srs.add', [$course, $slug])
                : null,
            'recallEnabled' => $recallEnabled,
        ]);
    }

    /**
     * H8792 — «в колоду» on a course pack, plus the one-week recall prompt.
     *
     * Positions only; the card and prompt are built server-side from the pinned
     * feed. A duplicate card creates no second prompt.
     */
    public function addCourseToSrs(Request $request, string $course, string $slug): RedirectResponse
    {
        $this->authorizeCourseReader($request, $course);
        abort_unless(CourseReadingPacks::offers($course, $slug), 404);
        abort_unless(RecallPilot::enabledFor($course), 404);

        $validated = $request->validate([
            'sentence' => ['required', 'integer', 'min:0'],
            'token' => ['required', 'integer', 'min:0'],
        ]);

        $result = app(ReadingWordCollector::class)->collect(
            user: $request->user(),
            course: $course,
            pack: CourseReadingPacks::read($slug),
            sentenceIndex: (int) $validated['sentence'],
            tokenIndex: (int) $validated['token'],
            scheduleRecall: true,
        );

        abort_if($result['status'] === 'not_found', 404);

        return back()
            ->with('reading_srs_status', $result['status'])
            ->with('reading_srs_word', $result['word']);
    }

    /**
     * H2168 — the course path's single gate, deliberately NOT stacked on
     * features.kosha_reader: each course carries its own deploy switch inside
     * config/cohort_courses.php, checked by hasEntitlement(). Fails closed for a
     * guest, an unknown slug, a disabled course and a non-payer alike.
     */
    private function authorizeCourseReader(Request $request, string $course): void
    {
        abort_unless(CourseCohortEntitlement::hasEntitlement($request->user(), $course), 404);
    }
}
