<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Support\BuhlerLessonPages;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 14-12-2026: CI proves the lesson route against MySQL fixtures, but the
 * production path under a real paid student was checked once by hand. Make
 * that check repeatable without printing the page (and therefore without
 * leaking a student's cabinet HTML into logs or chat).
 *
 * The request runs in-process under the given user, inside a transaction
 * that is always rolled back, with the null queue driver. Only status,
 * byte count and marker presence are printed.
 */
final class ProbeBuhlerLessonRender extends Command
{
    protected $signature = 'buhler:probe-lesson
        {user_id : Internal id of the paid student to impersonate}
        {--lesson= : Probe one lesson id instead of both}
        {--slug= : Course slug; defaults to the flagship Bühler slug}';

    protected $description = 'Render the paid Bühler lesson route under a real student and report markers only';

    public function handle(): int
    {
        $userId = (int) $this->argument('user_id');
        $slug = (string) ($this->option('slug') ?: BuhlerLessonPages::COURSE_SLUG);
        $onlyLesson = $this->option('lesson') !== null ? (int) $this->option('lesson') : null;

        $user = User::find($userId);
        if ($user === null) {
            $this->error('user not found');

            return self::FAILURE;
        }

        $course = Course::where('slug', $slug)->first();
        if ($course === null) {
            $this->error('course not found');

            return self::FAILURE;
        }

        $expectedTitles = array_column(BuhlerLessonPages::pages(), 'title');
        $query = Lesson::query()
            ->where('course_id', $course->id)
            ->whereIn('title', $expectedTitles);
        if ($onlyLesson !== null) {
            $query->where('id', $onlyLesson);
        }

        $lessons = $query->orderBy('block_number')->get();
        if ($lessons->isEmpty()) {
            $this->error('no Bühler lesson rows found');

            return self::FAILURE;
        }

        // The seeder identifies each lesson by course and title. Compare the
        // entire list so a duplicate cannot mask a missing title.
        $actualTitles = $lessons->pluck('title')->all();
        sort($actualTitles, SORT_STRING);
        sort($expectedTitles, SORT_STRING);
        $matches = $onlyLesson === null
            ? $actualTitles === $expectedTitles
            : count($actualTitles) === 1 && in_array($actualTitles[0], $expectedTitles, true);
        if (! $matches) {
            $this->error('Bühler lesson selection mismatch');

            return self::FAILURE;
        }

        // No queued side effects, no session file writes, no mail delivery.
        config([
            'queue.default' => 'null',
            'session.driver' => 'array',
            'mail.default' => 'log',
        ]);

        Auth::shouldUse('web');
        Auth::guard('web')->setUser($user);

        $baseLevel = DB::connection()->transactionLevel();
        DB::beginTransaction();
        $failed = false;

        try {
            foreach ($lessons as $lesson) {
                $failed = $this->probe($lesson, $course) || $failed;
            }
        } catch (Throwable $e) {
            $this->error('probe-error='.$e::class);

            return self::FAILURE;
        } finally {
            // Roll back only the levels this command opened: RefreshDatabase
            // tests already hold an outer transaction of their own.
            while (DB::connection()->transactionLevel() > $baseLevel) {
                DB::rollBack();
            }

            Auth::forgetGuards();
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function probe(Lesson $lesson, Course $course): bool
    {
        $source = collect(BuhlerLessonPages::pages())
            ->firstWhere('title', $lesson->title);

        $markers = $source === null ? [] : $this->markers((string) $source['html']);

        $uri = route('student.lesson', [
            'slug' => $course->slug,
            'lessonId' => $lesson->id,
        ], false);

        $request = Request::create($uri, 'GET');
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(static fn () => Auth::guard('web')->user());

        $kernel = app(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        $status = $response->getStatusCode();
        $body = (string) $response->getContent();

        $missing = [];
        foreach ($markers as $marker) {
            if (! str_contains($body, $marker)) {
                $missing[] = $marker;
            }
        }

        // Deliberately no title, no HTML, no user data — only presence facts.
        $this->line(sprintf(
            'lesson=%d status=%d bytes=%d markers=%d/%d missing=%s',
            $lesson->id,
            $status,
            strlen($body),
            count($markers) - count($missing),
            count($markers),
            $missing === [] ? '-' : implode(',', $missing),
        ));

        return $status !== Response::HTTP_OK || $missing !== [];
    }

    /**
     * @return list<string>
     */
    private function markers(string $source): array
    {
        preg_match_all('/HB-\d+/', $source, $matches);

        $markers = array_values(array_unique($matches[0]));

        foreach ([
            'Маршрут чтения',
            'Проверка утверждений учебника',
            'Чего здесь нет',
            'OVERSTATED',
            'Зализняк-1975',
        ] as $phrase) {
            if (str_contains($source, $phrase)) {
                $markers[] = $phrase;
            }
        }

        return $markers;
    }
}
