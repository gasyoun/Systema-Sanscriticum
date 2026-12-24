<?php

namespace App\Http\Controllers;

use App\Http\Middleware\CaptureAttribution;
use App\Models\LandingPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class PromoController extends Controller
{
    public function show(Request $request, string $slug): View|RedirectResponse
    {
        // Кэшируем результат на 24 часа (86400 секунд).
        // Ключ кэша уникален для каждого лендинга, например: 'promo_page_sanskrit-bazoviy'
        $page = Cache::remember("promo_page_{$slug}", now()->addDay(), function () use ($slug) {
            return LandingPage::where('slug', $slug)
                ->where('is_active', true)
                ->firstOrFail();
        });

        // The old intro landing only advertises the offer; registration lives
        // on the current marathon page, which also knows if a live session is staffed.
        if ($slug === config('marathon.landing_slug')) {
            return redirect()->route('marathon.show', $request->query())->withFragment('marathon-form');
        }

        $useBuilder = ! empty($page->content) && is_array($page->content) && count($page->content) > 0;

        // The January promo keeps its own copy; its hero leads to the deva
        // form rather than opening a builder form this page does not include.
        $januaryRegistrationHref = $useBuilder && $slug === config('marathon.january_landing_slug')
            ? route('marathon.january.show', $request->only(CaptureAttribution::UTM_FIELDS)).'#marathon-form'
            : null;

        return view($useBuilder ? 'promo.show' : 'promo.legacy', compact('page', 'januaryRegistrationHref'));
    }
}
