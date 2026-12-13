<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Membership\ClubEntitlement;
use App\Services\Membership\ThreeTierOffer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * H8849 — lesson-first конкорданс и гиды Бюлера как клубный сервис в ЛК.
 *
 * Витрина-хаб: 48 уроков Бюлера; на каждый урок — поурочный конкорданс
 * (переиспользует /dvaram/concordance с фильтром по уроку, второй запрос
 * не плодим) и письменный гид-разбор из resources/data/lesson_first_guides.json.
 * Гиды доставляются экспортом из SanskritGrammar (фаза 2 handoff H8849) и
 * лежат ПРИВАТНО в Systema — никаких ссылок на публичный GitHub Pages
 * (решения D6/D9 раунда /grill-with-docs 08-12-2026).
 *
 * Гейт (D7): capability membership.capabilities.lesson_first_concordance,
 * минимум Club (D8: входит в клуб 2000 ₽/мес, отдельного чекаута нет —
 * цены и тиры membership.php не меняются). Маршрут стоит в группе кабинета
 * за middleware auth — гость редиректится на login (house-поведение всех
 * dvaram-поверхностей); подписчик без права — тизер с CTA на /klub,
 * НЕ 403-простыня; скрытая витрина — 404, как у остальных.
 */
final class LessonFirstController extends Controller
{
    public function __invoke(Request $request, ClubEntitlement $entitlement): View
    {
        abort_unless(app(ThreeTierOffer::class)->surfacesVisibleFor($request->user()), 404);

        $user = $request->user();
        $canView = $entitlement->allows($user, 'lesson_first_concordance');

        $guides = [];
        $lessons = [];

        if ($canView) {
            $guides = $this->loadGuides();
            $lessons = $this->loadLessons($guides);
        }

        return view('dvaram.buhler', [
            'canView' => $canView,
            'lessons' => $lessons,
            'guideCount' => count(array_filter($lessons, fn (array $l): bool => $l['guide'] !== null)),
        ]);
    }

    /**
     * Индекс уроков из живого конкорданса грамматик — derive-don't-store:
     * отдельная копия 48 заголовков не заводится.
     *
     * @param  array<string, array<string, mixed>>  $guides
     * @return list<array<string, mixed>>
     */
    private function loadLessons(array $guides): array
    {
        $path = resource_path('data/grammar_concordance.json');
        abort_unless(is_file($path), 404);

        $payload = json_decode((string) file_get_contents($path), true) ?: [];
        $lessons = is_array($payload['lessons'] ?? null) ? $payload['lessons'] : [];

        return array_values(array_map(function (array $lesson) use ($guides): array {
            $roman = (string) ($lesson['lesson'] ?? '');
            $guide = $guides[$roman] ?? null;
            if (is_array($guide)) {
                $guide['html'] = Str::markdown((string) ($guide['markdown'] ?? ''), [
                    'html_input' => 'strip',
                    'allow_unsafe_links' => false,
                ]);
            } else {
                $guide = null;
            }

            return [
                'roman' => $roman,
                'title' => (string) ($lesson['title'] ?? ''),
                'topics' => is_array($lesson['topics'] ?? null) ? count($lesson['topics']) : 0,
                'claims' => is_array($lesson['claims'] ?? null) ? count($lesson['claims']) : 0,
                'concordance_url' => route('student.concordance', ['lesson' => $roman]),
                'guide' => $guide,
            ];
        }, $lessons));
    }

    /**
     * Гиды-разборы. Путь — ключ конфига membership.lesson_first.guides_path
     * (относительный к resources/ или абсолютный), чтобы деплой/тесты могли
     * подсунуть другой файл без правки кода. Файл отсутствует или items
     * пуст — гидов нет, страница честно это показывает.
     *
     * @return array<string, array<string, mixed>>
     */
    private function loadGuides(): array
    {
        $configured = (string) config('membership.lesson_first.guides_path', 'data/lesson_first_guides.json');
        if ($configured === '') {
            return [];
        }

        $path = is_file($configured) ? $configured : resource_path($configured);
        if (! is_file($path)) {
            return [];
        }

        $payload = json_decode((string) file_get_contents($path), true) ?: [];

        return is_array($payload['items'] ?? null) ? $payload['items'] : [];
    }
}
