<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Membership\ClubEntitlement;
use App\Services\Membership\ThreeTierOffer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * H8849: lesson-first разборы Бюлера как клубный сервис в личном кабинете.
 *
 * Письменная часть (поурочный конкорданс + гиды-маршруты) отдаётся целиком
 * из приватных данных Systema (resources/data/*.json); публичный сайт
 * SanskritGrammar в контур не входит и ссылкой не используется (D6/D9,
 * раунд 08-12-2026). Гейт — capability `lesson_first_concordance`
 * (минимальный тир club, D7); в клубную цену сервис входит без отдельного
 * чекаута (D8). Пользователь без права видит тизер с CTA на страницу
 * членства, а не 403-простыню.
 */
final class LessonFirstController extends Controller
{
    /** Сколько уроков показывает тизер (D9: публично — первые 5 уроков). */
    private const TEASER_LESSONS = 5;

    public function __invoke(Request $request, ClubEntitlement $entitlement): View
    {
        abort_unless(app(ThreeTierOffer::class)->surfacesVisibleFor($request->user()), 404);

        $concordance = $this->loadJson('grammar_concordance.json');
        $lessons = is_array($concordance['lessons'] ?? null) ? $concordance['lessons'] : [];
        $guides = $this->loadGuides();

        $allLessons = array_map(
            fn (array $l): array => ['lesson' => (string) ($l['lesson'] ?? ''), 'title' => (string) ($l['title'] ?? '')],
            $lessons
        );

        if (! $entitlement->allows($request->user(), 'lesson_first_concordance')) {
            return view('dvaram.lesson-first', [
                'canView' => false,
                'teaserLessons' => array_slice($allLessons, 0, self::TEASER_LESSONS),
                'totalLessons' => count($allLessons),
                'guidedLessons' => count($guides),
            ]);
        }

        $q = mb_strtolower(trim((string) $request->query('q', '')));
        $selectedLesson = trim((string) $request->query('lesson', ''));

        $filtered = [];
        foreach ($lessons as $lesson) {
            $lessonId = (string) ($lesson['lesson'] ?? '');
            if ($selectedLesson !== '' && $lessonId !== $selectedLesson) {
                continue;
            }

            $topics = is_array($lesson['topics'] ?? null) ? $lesson['topics'] : [];
            if ($q !== '') {
                $topics = array_values(array_filter($topics, function (array $topic) use ($q, $lesson): bool {
                    $haystack = mb_strtolower(json_encode([
                        $lesson['lesson'] ?? '',
                        $lesson['title'] ?? '',
                        $topic['key'] ?? '',
                        $topic['title'] ?? '',
                        $topic['buhler_locus'] ?? '',
                        $topic['spots'] ?? [],
                        $topic['exceptions'] ?? [],
                        $topic['notes'] ?? '',
                    ], JSON_UNESCAPED_UNICODE) ?: '');

                    return str_contains($haystack, $q);
                }));
            }

            if ($q !== '' && $topics === []) {
                continue;
            }

            $lesson['topics'] = $topics;
            $lesson['guide'] = $guides[$lessonId] ?? null;
            $filtered[] = $lesson;
        }

        return view('dvaram.lesson-first', [
            'canView' => true,
            'lessons' => $filtered,
            'allLessons' => $allLessons,
            'q' => $q,
            'selectedLesson' => $selectedLesson,
            'hypothesis' => (string) ($concordance['hypothesis'] ?? ''),
            'guidedLessons' => count($guides),
        ]);
    }

    /**
     * Гиды-маршруты (route/gaps, F4-слой) — приватный файл Systema,
     * извлечён дословно из LessonConcordance/topics.yml; полная побайтовая
     * сверка экспорта — фаза 2 (H8849).
     *
     * @return array<string, array<string, mixed>>
     */
    private function loadGuides(): array
    {
        $payload = $this->loadJson('lesson_first_guides.json');
        $lessons = $payload['lessons'] ?? [];

        return is_array($lessons) ? $lessons : [];
    }

    /** @return array<string, mixed> */
    private function loadJson(string $file): array
    {
        $path = resource_path('data/'.$file);
        abort_unless(is_file($path), 404);

        return json_decode((string) file_get_contents($path), true) ?: [];
    }
}
