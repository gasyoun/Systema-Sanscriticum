<?php

namespace App\Http\Controllers;

use App\Models\Dictionary;
use App\Models\DictionaryWord;
use App\Services\SanskritGlossary;
use App\Support\CdslLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

/**
 * SEO P2 (H204) — public dictionary entity pages `/slovar`.
 *
 * Wave 0: every page is `noindex,follow` (see config/dictionary_seo.php + the
 * `isIndexable()` model gate) and word URLs are withheld from the sitemap. The
 * pages exist and interlink now; indexing is a monitored follow-on wave.
 */
class DictionaryPageController extends Controller
{
    /** Hub `/slovar` — dictionaries overview + a paginated word list (optional ?dict= filter). */
    public function index(Request $request): View
    {
        $dictionaries = Dictionary::where('is_active', true)
            ->withCount(['words' => fn ($q) => $q->whereNotNull('slug')])
            ->orderBy('name')
            ->get();

        $activeDictionaryId = $request->integer('dict') ?: null;
        $activeDictionary = $activeDictionaryId
            ? $dictionaries->firstWhere('id', $activeDictionaryId)
            : null;

        $words = DictionaryWord::query()
            ->whereNotNull('slug')
            ->whereHas('dictionary', fn ($q) => $q->where('is_active', true))
            ->when($activeDictionary, fn ($q) => $q->where('dictionary_id', $activeDictionary->id))
            ->orderBy('iast')
            ->orderBy('id')
            ->paginate(60, ['id', 'dictionary_id', 'slug', 'iast', 'devanagari', 'cyrillic'])
            ->withQueryString();

        return view('slovar.index', [
            'dictionaries' => $dictionaries,
            'activeDictionary' => $activeDictionary,
            'words' => $words,
        ]);
    }

    /**
     * Keep the legacy address for a unique spelling (decision D3). If the ASCII
     * slug denotes different spellings, let readers choose an exact headword.
     */
    public function show(string $slug, SanskritGlossary $glossary, ?string $variant = null): View|RedirectResponse
    {
        $entries = DictionaryWord::query()
            ->where('slug', $slug)
            ->whereHas('dictionary', fn ($q) => $q->where('is_active', true))
            ->with('dictionary')
            ->get();

        abort_if($entries->isEmpty(), 404);

        $spellings = $entries->groupBy(fn (DictionaryWord $word): string => $word->headwordVariantKey());
        if ($variant === null && $spellings->count() > 1) {
            return view('slovar.variants', [
                'slug' => $slug,
                'spellings' => $spellings,
                'indexable' => $entries->contains(fn (DictionaryWord $word): bool => $word->isIndexable()),
            ]);
        }

        if ($variant !== null) {
            $entries = $spellings->get($variant);
            abort_if($entries === null, 404);
            if ($spellings->count() === 1) {
                return redirect()->route('slovar.show', $slug);
            }
        }

        $legacyUrl = route('slovar.show', $slug);
        $canonical = $variant === null ? $legacyUrl : route('slovar.variant', [$slug, $variant]);

        // Canonical → the richest source (longest translation) of this spelling.
        $primary = $entries->sortByDesc(fn ($w) => mb_strlen((string) $w->translation))->first();

        // D4: emit `sameAs` only for mappings that actually exist (never guess).
        $sameAs = $entries
            ->pluck('wikidata_qid')
            ->filter()
            ->unique()
            ->map(fn ($qid) => rtrim(config('dictionary_seo.wikidata_base'), '/').'/'.$qid)
            ->values();

        // Related headwords from the same dictionaries (cheap internal linking; feeds P1-b).
        $dictionaryIds = $entries->pluck('dictionary_id')->unique()->sort()->values()->all();
        $identity = hash('sha256', serialize([$slug, $dictionaryIds]));
        // A fixed number of slots bounds cache growth even when many headwords are visited.
        $key = 'slovar:related:v1:'.substr($identity, 0, 3);
        $cached = Cache::get($key);
        if (($cached['identity'] ?? null) === $identity) {
            $related = collect($cached['words']);
        } else {
            $related = DictionaryWord::query()
                ->whereIn('dictionary_id', $dictionaryIds)
                ->whereNotNull('slug')
                ->where('slug', '!=', $slug)
                ->inRandomOrder()
                ->limit(12)
                ->get(['slug', 'iast', 'devanagari', 'cyrillic'])
                ->unique('slug')
                ->take(8)
                ->values();

            Cache::put($key, ['identity' => $identity, 'words' => $related->all()], 300);
        }

        // H344 — корпусная Sa→Ru глосса из вендорного фида (за фича-флагом, по умолч. OFF).
        // Enrich по каноническому (самому «богатому») слову; null, когда флаг выкл /
        // слово не засвидетельствовано в корпусе.
        $enrichment = $glossary->enrich($primary);

        // H3762 — Cologne CDSL link-out (server-side URLs; empty when no SLP1 key resolves).
        $cdslLinks = CdslLinks::forIast($primary->iast);

        return view('slovar.show', [
            'slug' => $slug,
            'canonical' => $canonical,
            'variantsUrl' => $variant === null ? null : $legacyUrl,
            'entries' => $entries,
            'primary' => $primary,
            'sameAs' => $sameAs,
            'related' => $related,
            'indexable' => $entries->contains(fn ($w) => $w->isIndexable()),
            'enrichment' => $enrichment,
            'cdslLinks' => $cdslLinks,
        ]);
    }
}
