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

        $filtered = $all;
        if ($q !== '' || $dict !== '') {
            $filtered = array_values(array_filter($all, function (array $row) use ($q, $dict): bool {
                if ($dict !== '') {
                    $dicts = explode(' ', (string) ($row['dicts'] ?? ''));
                    if (! in_array($dict, $dicts, true)) {
                        return false;
                    }
                }
                if ($q === '') {
                    return true;
                }

                return str_contains(mb_strtolower((string) ($row['iast'] ?? '')), $q)
                    || str_contains(mb_strtolower((string) ($row['slp1'] ?? '')), $q);
            }));
        }

        return view('dvaram.kosha', [
            'items' => array_slice($filtered, 0, 100),
            'matchCount' => count($filtered),
            'totalIndexed' => (int) ($payload['total_indexed'] ?? count($all)),
            'q' => (string) $request->query('q', ''),
            'dict' => $dict,
        ]);
    }
}
