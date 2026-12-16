<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Membership\ClubEntitlement;
use App\Services\Membership\ThreeTierOffer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

final class GrammarConcordanceController extends Controller
{
    public function __invoke(Request $request, ClubEntitlement $entitlement): View
    {
        abort_unless(app(ThreeTierOffer::class)->surfacesVisibleFor($request->user()), 404);

        abort_unless($entitlement->allows($request->user(), 'grammar_concordance'), 403);

        $path = resource_path('data/grammar_concordance.json');
        abort_unless(is_file($path), 404);

        $payload = json_decode((string) file_get_contents($path), true) ?: [];
        $lessons = is_array($payload['lessons'] ?? null) ? $payload['lessons'] : [];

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
            $filtered[] = $lesson;
        }

        return view('dvaram.concordance', [
            'lessons' => $filtered,
            'allLessons' => array_map(
                fn (array $l): array => ['lesson' => (string) ($l['lesson'] ?? ''), 'title' => (string) ($l['title'] ?? '')],
                $lessons
            ),
            'q' => (string) $request->query('q', ''),
            'selectedLesson' => $selectedLesson,
            'hypothesis' => (string) ($payload['hypothesis'] ?? ''),
        ]);
    }
}
