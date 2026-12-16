<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Membership\ClubEntitlement;
use App\Services\Membership\ThreeTierOffer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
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
 *
 * H9063 (гриль-раунд 15-12-2026, вердикты MG): локусы — человекочитаемые
 * цели без ссылок (D6 не трогаем); порядок свидетелей — русско-первый
 * (читательский, не доказательный — методология RU_CONCORDANCE § 1);
 * лемма-слой из topics.yml рендерится таблицей; «ещё в уроках» — и блок
 * в карточке темы, и отдельная страница «тема → уроки» (внутренние
 * ссылки only).
 */
final class LessonFirstController extends Controller
{
    /** Сколько уроков показывает тизер (D9: публично — первые 5 уроков). */
    private const TEASER_LESSONS = 5;

    /**
     * Русско-первый порядок свидетелей (H9063; методология RU_CONCORDANCE
     * § 1: Кочергина, Кнауэр, Зализняк 1975/1978/2004, Толчельников,
     * Dhātu-2014, Фриш; затем нерусский аппарат). Ранг = порядок чтения,
     * НЕ сила свидетеля. Неизвестные коды идут последними, в порядке JSON.
     */
    private const SPOT_RANKS = [
        'kochergina-lesson' => 1,
        'knauer-fraza' => 2,
        'zalizniak-1975' => 3,
        'zalizniak-1978-sec' => 4,
        'zalizniak-1978' => 4,
        'zalizniak-2004' => 5,
        'talmud' => 6,
        'morphoclass' => 6,
        'dhatu' => 7,
        'frish' => 8,
        'apte' => 9,
        'whitney-sec' => 10,
        'whitney' => 10,
        'speyer' => 11,
        'sangram-article' => 12,
        'panini' => 13,
        'dcs' => 14,
    ];

    /**
     * Словарь человекочитаемых целей (H9063, вердикт Q9): префикс → шаблон
     * метки; {s} = суффикс кода. Ссылок нет — D6 (запрет ссылок из клуба
     * на публичный GitHub Pages) не трогается. Неизвестный код рендерится
     * как есть — честный fallback.
     */
    private const SPOT_LABELS = [
        'kochergina-lesson' => 'Кочергина 1998, занятие {s}',
        'knauer-fraza' => 'Кнауэр 1908, фраза {s}',
        'zalizniak-1975' => 'Зализняк 1975, {s}',
        'zalizniak-1978-sec' => 'Зализняк 1978, §{s}',
        'zalizniak-1978' => 'Зализняк 1978, {s}',
        'zalizniak-2004' => 'Зализняк 2004, {s}',
        'talmud' => 'Толчельников 2026 (Талмуд), {s}',
        'morphoclass' => 'Толчельников 2026, морфоклассы, {s}',
        'dhatu' => 'Dhātu 2014 (Гасунс), {s}',
        'frish' => 'Фриш, Хрестоматия т. I, {s}',
        'apte' => 'Apte 1885, §{s}',
        'whitney-sec' => 'Whitney 1889, §{s}',
        'whitney' => 'Whitney 1889, {s}',
        'speyer' => 'Speyer 1886, {s}',
        'sangram-article' => 'SANGRAM, статья {s}',
        'panini' => 'Pāṇini, {s}',
        'dcs' => 'DCS, {s}',
    ];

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
                        $topic['lemmas'] ?? [],
                    ], JSON_UNESCAPED_UNICODE) ?: '');

                    return str_contains($haystack, $q);
                }));
            }

            if ($q !== '' && $topics === []) {
                continue;
            }

            $lesson['topics'] = array_map(
                fn (array $topic): array => $this->prepareTopic($topic),
                is_array($topics) ? $topics : []
            );
            $lesson['guide'] = $guides[$lessonId] ?? null;
            $filtered[] = $lesson;
        }

        return view('dvaram.lesson-first', [
            'canView' => true,
            'lessons' => $filtered,
            'allLessons' => $allLessons,
            'topicSiblings' => $this->topicIndex($lessons),
            'q' => $q,
            'selectedLesson' => $selectedLesson,
            'hypothesis' => (string) ($concordance['hypothesis'] ?? ''),
            'guidedLessons' => count($guides),
        ]);
    }

    /**
     * H9063: страница «тема → уроки» — обратный указатель по всем 48 урокам.
     * Та же capability (D7); ссылки из неё — только внутренние, на
     * /dvaram/lesson-first?lesson=X (D6: никаких ссылок на публичные Pages).
     */
    public function topics(Request $request, ClubEntitlement $entitlement): View|RedirectResponse
    {
        abort_unless(app(ThreeTierOffer::class)->surfacesVisibleFor($request->user()), 404);

        if (! $entitlement->allows($request->user(), 'lesson_first_concordance')) {
            return redirect()->route('student.lesson-first');
        }

        $concordance = $this->loadJson('grammar_concordance.json');
        $lessons = is_array($concordance['lessons'] ?? null) ? $concordance['lessons'] : [];
        $index = $this->topicIndex($lessons);

        $q = mb_strtolower(trim((string) $request->query('q', '')));
        $index = $this->topicIndex($lessons);
        if ($q !== '') {
            $index = array_filter($index, fn (array $t): bool => str_contains(
                mb_strtolower(($t['title'] ?? '').' '.($t['key'] ?? '')),
                $q
            ));
        }

        return view('dvaram.lesson-first-topics', [
            'topics' => array_values($index),
            'totalLessons' => count($lessons),
            'q' => $q,
        ]);
    }

    /**
     * Обратный индекс: ключ темы → заголовок + все уроки, где тема встречается
     * (порядок уроков — как в JSON, т.е. канонический порядок topics.yml).
     *
     * @param  array<int, array<string, mixed>>  $lessons
     * @return array<string, array<string, mixed>>
     */
    private function topicIndex(array $lessons): array
    {
        $index = [];
        foreach ($lessons as $lesson) {
            $lessonId = (string) ($lesson['lesson'] ?? '');
            $lessonTitle = (string) ($lesson['title'] ?? '');
            foreach ((is_array($lesson['topics'] ?? null) ? $lesson['topics'] : []) as $topic) {
                $key = (string) ($topic['key'] ?? '');
                if ($key === '') {
                    continue;
                }
                if (! isset($index[$key])) {
                    $index[$key] = [
                        'key' => $key,
                        'title' => (string) ($topic['title'] ?? $key),
                        'lessons' => [],
                    ];
                }
                $index[$key]['lessons'][] = ['lesson' => $lessonId, 'title' => $lessonTitle];
            }
        }

        return $index;
    }

    /**
     * Готовит тему к рендеру: spots → читаемый русско-первый список.
     *
     * @param  array<string, mixed>  $topic
     * @return array<string, mixed>
     */
    private function prepareTopic(array $topic): array
    {
        $spots = [];
        foreach ((is_array($topic['spots'] ?? null) ? $topic['spots'] : []) as $locus => $quote) {
            $spots[] = [
                'code' => (string) $locus,
                'label' => $this->spotLabel((string) $locus),
                'quote' => (string) $quote,
            ];
        }
        usort($spots, fn (array $a, array $b): int => $this->spotRank($a['code']) <=> $this->spotRank($b['code']));
        $topic['spots_prepared'] = $spots;

        return $topic;
    }

    /** Человекочитаемая метка локуса; неизвестный код — как есть. */
    private function spotLabel(string $locus): string
    {
        $sep = strpos($locus, ':');
        if ($sep === false) {
            return $locus;
        }
        $prefix = substr($locus, 0, $sep);
        $suffix = substr($locus, $sep + 1);
        $template = self::SPOT_LABELS[$prefix] ?? null;
        if ($template === null) {
            return $locus;
        }
        if ($prefix === 'dhatu') {
            $known = [
                'glava7-ukazatel-zaliznyaka' => 'глава 7 — указатель корней по Зализняку',
            ];
            $suffix = $known[$suffix] ?? $suffix;
        }

        return str_replace('{s}', $suffix, $template);
    }

    private function spotRank(string $locus): int
    {
        $prefix = explode(':', $locus)[0];

        return self::SPOT_RANKS[$prefix] ?? 99;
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
