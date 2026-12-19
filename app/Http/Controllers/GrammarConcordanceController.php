<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Membership\ClubEntitlement;
use App\Services\Membership\ThreeTierOffer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

final class GrammarConcordanceController extends Controller
{
    public function __invoke(Request $request, ClubEntitlement $entitlement): View
    {
        abort_unless(app(ThreeTierOffer::class)->surfacesVisibleFor($request->user()), 404);

        abort_unless($entitlement->allows($request->user(), 'grammar_concordance'), 403);

        $path = resource_path('data/grammar_concordance.json');
        abort_unless(is_file($path), 404);

        $source = (string) file_get_contents($path);
        $payload = json_decode($source, true) ?: [];
        $lessons = is_array($payload['lessons'] ?? null) ? $payload['lessons'] : [];

        $q = mb_strtolower(trim((string) $request->query('q', '')));
        $selectedLesson = trim((string) $request->query('lesson', ''));

        // A lesson-scoped query only normalizes that lesson. Do not fetch
        // the whole cached corpus for a handful of topics.
        $searchIndex = $q !== '' && $selectedLesson === '' ? $this->searchIndex($source, $lessons) : [];
        $filtered = [];
        foreach ($lessons as $lessonKey => $lesson) {
            $lessonId = (string) ($lesson['lesson'] ?? '');
            if ($selectedLesson !== '' && $lessonId !== $selectedLesson) {
                continue;
            }

            $topics = is_array($lesson['topics'] ?? null) ? $lesson['topics'] : [];
            if ($q !== '') {
                $lessonIndex = $searchIndex[$lessonKey] ?? [];
                $topics = array_values(array_filter(
                    $topics,
                    fn (array $topic, int|string $key): bool => str_contains(
                        $lessonIndex[$key] ?? $this->searchText($lesson, $topic),
                        $q,
                    ),
                    ARRAY_FILTER_USE_BOTH,
                ));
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

    private function searchIndex(string $source, array $lessons): array
    {
        $key = 'grammar-concordance:search-index:v1';
        $version = hash('xxh128', $source).':'.mb_internal_encoding();
        $cached = Cache::get($key);
        if (($cached['version'] ?? null) === $version) {
            return $cached['topics'];
        }

        // Preserve the exact old search text, including JSON punctuation and Unicode casing.
        $index = [];
        foreach ($lessons as $lessonKey => $lesson) {
            $topics = is_array($lesson['topics'] ?? null) ? $lesson['topics'] : [];
            foreach ($topics as $topicKey => $topic) {
                $index[$lessonKey][$topicKey] = $this->searchText($lesson, $topic);
            }
        }

        Cache::put($key, ['version' => $version, 'topics' => $index], 3600);

        return $index;
    }

    private function searchText(array $lesson, array $topic): string
    {
        return mb_strtolower(json_encode([
            $lesson['lesson'] ?? '',
            $lesson['title'] ?? '',
            $topic['key'] ?? '',
            $topic['title'] ?? '',
            $topic['buhler_locus'] ?? '',
            $topic['spots'] ?? [],
            $topic['exceptions'] ?? [],
            $topic['notes'] ?? '',
        ], JSON_UNESCAPED_UNICODE) ?: '');
    }
}
