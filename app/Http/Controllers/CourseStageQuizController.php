<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\CourseQuiz;
use App\Models\CourseQuizAttempt;
use App\Models\Lesson;
use App\Services\Membership\ClubEntitlement;
use App\Support\CourseFinalRewards;
use App\Support\CourseStageQuiz;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Квиз этапа курса: интерактивная проверка после прохождения этапа мини-курса.
 * Доступ — как у страницы курса: активный курс + группа (или клубное покрытие).
 *
 * Зачёт итогового теста (block_number вне этапов — «Финал») выдаёт награды:
 * персональный промокод на курс грамматики + приглашение на ближайшее
 * занятие «напевного» курса (CourseFinalRewards).
 */
class CourseStageQuizController extends Controller
{
    public function show(Request $request, string $slug, int $block): View
    {
        $user = $request->user();
        [$course, $quiz] = $this->resolveAccessibleQuiz($user, $slug, $block);

        $bestAttempt = $quiz->bestAttemptFor($user);

        return view('student.course-stage-quiz', [
            'course' => $course,
            'quiz' => $quiz,
            'questions' => CourseStageQuiz::questionsForDisplay($quiz, (int) $user->id),
            'result' => null,
            'answers' => [],
            'bestAttempt' => $bestAttempt,
            'rewards' => $this->rewardsFor($course, $quiz, $user, $bestAttempt?->passed ?? false),
        ]);
    }

    public function submit(Request $request, string $slug, int $block): View|RedirectResponse
    {
        $user = $request->user();
        [$course, $quiz] = $this->resolveAccessibleQuiz($user, $slug, $block);

        $rules = [];
        foreach ($quiz->questions as $question) {
            $rules['answers.'.$question->id] = 'required|integer';
        }
        $data = $request->validate($rules, ['required' => 'Отметьте вариант.']);

        $graded = CourseStageQuiz::grade($quiz, $data['answers']);

        CourseQuizAttempt::create([
            'user_id' => $user->id,
            'course_quiz_id' => $quiz->id,
            'score' => $graded['score'],
            'total' => $graded['total'],
            'passed' => $graded['passed'],
            'answers' => $data['answers'],
        ]);

        return view('student.course-stage-quiz', [
            'course' => $course,
            'quiz' => $quiz,
            'questions' => CourseStageQuiz::questionsForDisplay($quiz, (int) $user->id),
            'result' => $graded,
            'answers' => $data['answers'],
            'bestAttempt' => $quiz->bestAttemptFor($user),
            'rewards' => $this->rewardsFor($course, $quiz, $user, $graded['passed']),
        ]);
    }

    /**
     * Награды финала: промокод создаётся только при ЗАЧЁТЕ итогового теста
     * (повторная сдача/просмотр новой попытки код не плодят — детерминированный
     * код PREP50-{user}). Плюс студента записывают в группу ближайшего будущего
     * занятия «напевного» курса — бесплатное «прийти и попробовать».
     */
    private function rewardsFor(Course $course, CourseQuiz $quiz, $user, bool $passed): ?array
    {
        $isFinal = $this->isFinalQuiz($course, $quiz);

        if (! $isFinal || ! $passed) {
            return null;
        }

        $grammarCourse = CourseFinalRewards::grammarCourse();
        $grammarOpen = $grammarCourse !== null && (bool) $grammarCourse->is_active;
        $promo = $grammarOpen ? CourseFinalRewards::promoCodeFor($user) : null;
        $trialEvent = CourseFinalRewards::enrollToNearestTrialEvent();

        return [
            'promo_code' => $grammarOpen ? CourseFinalRewards::promoDisplayCode($user) : null,
            'promo_expires_at' => $promo?->expires_at,
            'grammar_course' => $grammarOpen ? $grammarCourse : null,
            'trial_event' => $trialEvent,
            'trial_course' => $trialEvent?->course,
        ];
    }

    /**
     * Курс по слагу + активный квиз этапа, с проверкой доступа как в showCourse:
     * активный курс и членство в группе (или клубное покрытие H2644).
     *
     * @return array{0: Course, 1: CourseQuiz}
     */
    private function resolveAccessibleQuiz($user, string $slug, int $block): array
    {
        $course = Course::resolveBySlugOrFail($slug);
        abort_unless($course->is_active, 404);

        $club = app(ClubEntitlement::class);
        $clubCovers = $club->coversCourse($user, $course);
        $inCourseGroup = $course->groups()->whereIn('groups.id', $user->groups->pluck('id'))->exists();
        abort_unless($clubCovers || $inCourseGroup, 404);

        // Видимость полки не открывает чужой этап. Клубный ключ block_N
        // пускает квиз только этого блока; финал и соседний блок остаются
        // за обычным платным доступом. Участник группы курса идёт прежним путём.
        if ($clubCovers && ! $inCourseGroup) {
            abort_unless($this->clubKeyOpensQuizBlock($club->extraTariffKeys($user, $course), $block), 404);
        }

        /** @var CourseQuiz|null $quiz */
        $quiz = $course->quizzes()
            ->where('block_number', $block)
            ->where('is_active', true)
            ->first();
        abort_if($quiz === null, 404);

        // Финал определяется номером квиза выше последнего блока курса.
        // Если блоки не заведены, квиз 2 уже считается итоговым, а ключ
        // полки block_2 этот номер открывает. Частичный ключ финал не
        // открывает: иначе зачёт выдаёт промокод и записывает в пробную группу.
        if ($clubCovers && ! $inCourseGroup && $this->isFinalQuiz($course, $quiz)) {
            abort_unless(in_array('full', $club->extraTariffKeys($user, $course), true), 404);
        }

        return [$course, $quiz];
    }

    private function isFinalQuiz(Course $course, CourseQuiz $quiz): bool
    {
        return $quiz->block_number > (int) $course->blocks->max('number') && $quiz->block_number > 1;
    }

    /**
     * Квиз этапа открыт, если ключ полки открывает сам блок или его половину.
     * `block_2_h1` не должен запирать квиз блока 2 и не открывает соседний блок.
     *
     * @param  list<string>  $keys
     */
    private function clubKeyOpensQuizBlock(array $keys, int $block): bool
    {
        foreach ([null, 1, 2] as $half) {
            $stage = new Lesson([
                'block_number' => $block,
                'block_half' => $half,
                'is_preview' => false,
            ]);
            if ($stage->isUnlockedBy($keys)) {
                return true;
            }
        }

        return false;
    }
}
