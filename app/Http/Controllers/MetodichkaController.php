<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Membership\ClubEntitlement;
use App\Services\Membership\ThreeTierOffer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class MetodichkaController extends Controller
{
    private const MIXED_BUHLER_HANDOUT = 'buhler-metodichka-buhler-v1-uprazhneniia-2026';

    public function index(Request $request, ClubEntitlement $entitlement): View
    {
        abort_unless(app(ThreeTierOffer::class)->surfacesVisibleFor($request->user()), 404);

        abort_unless($entitlement->allows($request->user(), 'metodichki'), 403);

        $items = $this->loadItems();
        $q = mb_strtolower(trim((string) $request->query('q', '')));

        if ($q !== '') {
            $items = array_values(array_filter($items, function (array $item) use ($q): bool {
                $haystack = mb_strtolower(($item['book_label'] ?? '').' '.($item['title'] ?? '').' '.($item['markdown'] ?? ''));

                return str_contains($haystack, $q);
            }));
        }

        $grouped = [];
        foreach ($items as $item) {
            $grouped[(string) ($item['book_label'] ?? 'Прочее')][] = $item;
        }

        return view('dvaram.metodichki', [
            'grouped' => $grouped,
            'q' => (string) $request->query('q', ''),
            'totalCount' => count($items),
        ]);
    }

    public function show(Request $request, ClubEntitlement $entitlement, string $slug): View
    {
        abort_unless(app(ThreeTierOffer::class)->surfacesVisibleFor($request->user()), 404);

        abort_unless($entitlement->allows($request->user(), 'metodichki'), 403);

        $items = $this->loadItems();
        $doc = collect($items)->firstWhere('slug', $slug);
        abort_if($doc === null, 404);

        $html = Str::markdown((string) ($doc['markdown'] ?? ''), [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);

        return view('dvaram.metodichka-show', [
            'doc' => $doc,
            'html' => $html,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadItems(): array
    {
        $path = resource_path('data/metodichki.json');
        abort_unless(is_file($path), 404);

        $payload = json_decode((string) file_get_contents($path), true) ?: [];

        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];

        // Keep the mixed-audience handout out of the pupil index, search and
        // detail until separate audience-approved versions are available.
        return array_values(array_filter(
            $items,
            static fn (array $item): bool => ($item['slug'] ?? null) !== self::MIXED_BUHLER_HANDOUT,
        ));
    }
}
