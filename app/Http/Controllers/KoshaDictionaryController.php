<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Membership\ClubEntitlement;
use App\Services\Membership\ThreeTierOffer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

final class KoshaDictionaryController extends Controller
{
    public function __invoke(Request $request, ClubEntitlement $entitlement): View
    {
        abort_unless(app(ThreeTierOffer::class)->surfacesVisibleFor($request->user()), 404);

        abort_unless($entitlement->allows($request->user(), 'maximum_tooling'), 403);

        $path = resource_path('data/kosha_dictionary.json');
        abort_unless(is_file($path), 404);

        $payload = json_decode((string) file_get_contents($path), true) ?: [];
        $all = is_array($payload['items'] ?? null) ? $payload['items'] : [];

        $q = mb_strtolower(trim((string) $request->query('q', '')));
        $dict = strtoupper(trim((string) $request->query('dict', '')));

        $limit = 100;
        if ($q === '' && $dict === '') {
            $items = array_slice($all, 0, $limit);
            $matchCount = count($all);
        } else {
            $items = [];
            $matchCount = 0;
            foreach ($all as $row) {
                if ($dict !== '') {
                    $dicts = explode(' ', (string) ($row['dicts'] ?? ''));
                    if (! in_array($dict, $dicts, true)) {
                        continue;
                    }
                }
                if ($q !== ''
                    && ! str_contains(mb_strtolower((string) ($row['iast'] ?? '')), $q)
                    && ! str_contains(mb_strtolower((string) ($row['slp1'] ?? '')), $q)) {
                    continue;
                }

                // Keep counting for the UI, but retain only the rows it displays.
                if ($matchCount < $limit) {
                    $items[] = $row;
                }
                $matchCount++;
            }
        }

        return view('dvaram.kosha', [
            'items' => $items,
            'matchCount' => $matchCount,
            'totalIndexed' => (int) ($payload['total_indexed'] ?? count($all)),
            'q' => (string) $request->query('q', ''),
            'dict' => $dict,
        ]);
    }
}
