<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\SrsDeck;
use App\Models\SrsReviewLog;
use App\Models\SrsReviewState;
use App\Services\Srs\Rating;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * SRS-карточки (H211, Wave 1). Тонкая обёртка: страница личного кабинета /
 * публичной пробы, встраивающая Livewire-компонент {@see SrsReview}.
 * Доступна только при включённом флаге srs.enabled (маршрут регистрируется
 * под тем же условием).
 *
 * Public trial: /koloda and /koloda/{slug} — system/public decks without auth.
 * Cabinet: /dvaram/koloda (hub) + /dvaram/koloda/{slug} (review) — auth required.
 * Legacy /srs and /dvaram/srs redirect 301 to the koloda paths.
 */
class SrsController extends Controller
{
    /** Путь /koloda/yazyk/{word} вместо ?lang= — словом, не кодом (H3093-паттерн). */
    private const PUBLIC_LANG_WORDS = ['sanskrit' => 'sa', 'hindi' => 'hi', 'vse' => 'all'];

    /**
     * Public hub of system/public decks (marketing trial, no login). Язык —
     * словесный сегмент пути (/koloda/yazyk/{word}), а не ?lang=: только одна
     * facet-размерность с тремя значениями, комбинаторики нет — все три
     * страницы index,follow, без сворачивания canonical.
     */
    public function publicIndex(Request $request, ?string $word = null): View|RedirectResponse
    {
        abort_unless((bool) config('srs.enabled'), 404);

        if ($request->filled('lang')) {
            $rawLang = $request->query('lang');
            $legacyLang = is_string($rawLang) ? strtolower($rawLang) : 'sa';
            $legacyWord = $legacyLang === 'sa' ? null : array_search($legacyLang, self::PUBLIC_LANG_WORDS, true);

            $filters = array_filter($this->activeTaxonomy($request));

            return $legacyWord
                ? redirect()->route('srs.index.lang', ['word' => $legacyWord, ...$filters], 301)
                : redirect()->route('srs.index', $filters, 301);
        }

        $lang = $word !== null ? self::PUBLIC_LANG_WORDS[$word] : 'sa';

        $decks = SrsDeck::query()
            ->select(['id', 'slug', 'name', 'language', 'topic', 'size_tier', 'difficulty'])
            ->whereIn('visibility', ['system', 'public'])
            ->whereDoesntHave('children') // H7966: сегменты мега-деков вместо пустого родителя
            ->tap(fn ($q) => $this->applyLanguageFilter($q, $lang))
            ->tap(fn ($q) => $this->applyTaxonomyFilters($q, $request))
            ->withCount('cards')
            ->orderByRaw("CASE WHEN visibility = 'system' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();

        return view('srs.public-index', [
            'decks' => $decks,
            'lang' => $lang,
            'langWord' => $word,
            'filters' => $this->activeTaxonomy($request),
            'topicOptions' => SrsDeck::TOPICS,
            'sizeOptions' => SrsDeck::SIZE_TIERS,
            'difficultyOptions' => SrsDeck::DIFFICULTIES,
        ]);
    }

    /**
     * Public per-deck review (guest trial or logged-in on the shareable URL).
     */
    public function publicReview(string $slug): View
    {
        abort_unless((bool) config('srs.enabled'), 404);

        // SEO-META-1: the page title/description used to be one hardcoded string for
        // every deck. Resolve the deck here so the shell can emit per-deck meta.
        $deck = SrsDeck::query()
            ->where('slug', $slug)
            ->whereIn('visibility', ['system', 'public'])
            ->first();

        return view('srs.public-review', ['slug' => $slug, 'deck' => $deck]);
    }

    /**
     * Cabinet hub: list decks with per-deck URLs (auth).
     */
    public function cabinetIndex(Request $request): View
    {
        abort_unless((bool) config('srs.enabled'), 404);

        $userId = Auth::id();
        $lang = $this->resolveLanguageFilter($request);

        $decks = SrsDeck::query()
            ->select(['id', 'slug', 'name', 'language', 'topic', 'size_tier', 'difficulty'])
            ->where(function ($q) use ($userId) {
                $q->whereIn('visibility', ['system', 'public'])
                    ->orWhere('user_id', $userId);
            })
            ->whereDoesntHave('children') // H7966: сегменты мега-деков вместо пустого родителя
            ->tap(fn ($q) => $this->applyLanguageFilter($q, $lang))
            ->tap(fn ($q) => $this->applyTaxonomyFilters($q, $request))
            ->withCount('cards')
            ->orderByRaw("CASE WHEN visibility = 'system' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();

        return view('student.srs-hub', [
            'decks' => $decks,
            'lang' => $lang,
            'filters' => $this->activeTaxonomy($request),
            'topicOptions' => SrsDeck::TOPICS,
            'sizeOptions' => SrsDeck::SIZE_TIERS,
            'difficultyOptions' => SrsDeck::DIFFICULTIES,
        ]);
    }

    /**
     * Cabinet per-deck review (auth) — URL is /dvaram/koloda/{slug}.
     */
    public function review(string $slug): View
    {
        abort_unless((bool) config('srs.enabled'), 404);

        return view('student.srs', ['slug' => $slug]);
    }

    /**
     * H1487 Wave 2 — student private-deck authoring UI (Livewire SrsDeckEditor).
     */
    public function decks(): View
    {
        abort_unless((bool) config('srs.enabled'), 404);

        return view('student.srs-decks');
    }

    /**
     * H447 — per-trainer stats dashboard. Progress bar per deck (cards with
     * a review state vs total cards in the deck), correct/incorrect ratio,
     * and a short error list (last 10 non-Good/Easy grades) sourced entirely
     * from srs_review_logs / srs_review_states — no new tables, per the
     * design doc's "the data is all there; only the view is missing".
     */
    public function stats(): View
    {
        abort_unless((bool) config('srs.enabled'), 404);

        $userId = Auth::id();

        $decks = SrsDeck::query()
            ->where(function ($q) use ($userId) {
                $q->whereIn('visibility', ['system', 'public'])
                    ->orWhere('user_id', $userId);
            })
            ->has('cards')
            ->withCount('cards')
            ->orderByRaw("CASE WHEN visibility = 'system' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();

        if ($decks->isEmpty()) {
            return view('student.srs-stats', ['stats' => collect()]);
        }

        $deckIds = $decks->modelKeys();
        $reviewedByDeck = SrsReviewState::query()
            ->join('srs_cards', 'srs_cards.id', '=', 'srs_review_states.card_id')
            ->where('srs_review_states.user_id', $userId)
            ->whereIntegerInRaw('srs_cards.deck_id', $deckIds)
            ->groupBy('srs_cards.deck_id')
            ->selectRaw('srs_cards.deck_id, COUNT(*) AS reviewed_count')
            ->pluck('reviewed_count', 'deck_id');

        $logs = SrsReviewLog::query()
            ->join('srs_cards', 'srs_cards.id', '=', 'srs_review_logs.card_id')
            ->where('srs_review_logs.user_id', $userId)
            ->whereIntegerInRaw('srs_cards.deck_id', $deckIds);
        $totals = (clone $logs)
            ->select('srs_cards.deck_id')
            ->selectRaw('COUNT(*) AS total_count, SUM(CASE WHEN srs_review_logs.rating >= ? THEN 1 ELSE 0 END) AS correct_count', [Rating::Good->value])
            ->groupBy('srs_cards.deck_id')
            ->get()
            ->keyBy('deck_id');

        $rankedErrors = (clone $logs)
            ->where('srs_review_logs.rating', '<', Rating::Good->value)
            ->select('srs_review_logs.*')
            ->selectRaw('srs_cards.deck_id AS current_deck_id')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY srs_cards.deck_id ORDER BY srs_review_logs.reviewed_at DESC, srs_review_logs.id DESC) AS deck_rank');

        $errorsByDeck = SrsReviewLog::query()
            ->fromSub($rankedErrors->toBase(), 'ranked_errors')
            ->where('deck_rank', '<=', 10)
            ->orderBy('deck_rank')
            ->with('card')
            ->get()
            ->groupBy('current_deck_id');

        $stats = $decks
            ->map(function (SrsDeck $deck) use ($reviewedByDeck, $totals, $errorsByDeck) {
                $totalCards = $deck->cards_count;
                $reviewedCards = (int) $reviewedByDeck->get($deck->id, 0);
                $total = $totals->get($deck->id);
                $totalReviews = (int) ($total?->total_count ?? 0);
                $correct = (int) ($total?->correct_count ?? 0);
                $incorrect = $totalReviews - $correct;
                $errors = $errorsByDeck->get($deck->id, collect());

                return [
                    'deck' => $deck,
                    'total_cards' => $totalCards,
                    'reviewed_cards' => $reviewedCards,
                    // Never display a full bar while any card remains unreviewed.
                    'progress_pct' => $totalCards > 0
                        ? min($reviewedCards < $totalCards ? 99 : 100, (int) round($reviewedCards / $totalCards * 100))
                        : 0,
                    'total_reviews' => $totalReviews,
                    'correct' => $correct,
                    'incorrect' => $incorrect,
                    'accuracy_pct' => $totalReviews > 0 ? (int) round($correct / $totalReviews * 100) : 0,
                    'errors' => $errors,
                ];
            });

        return view('student.srs-stats', ['stats' => $stats]);
    }

    /**
     * H1992 — hub language filter. Default sa: null language treated as Sanskrit.
     * ?lang=sa|hi|all
     */
    private function resolveLanguageFilter(Request $request): string
    {
        $raw = $request->query('lang', 'sa');
        $lang = is_string($raw) ? strtolower($raw) : '';

        return in_array($lang, ['sa', 'hi', 'all'], true) ? $lang : 'sa';
    }

    /**
     * H7966 (трек А) — discovery-фильтры таксономии на обеих поверхностях
     * (/koloda и /dvaram/koloda), ?topic= / ?size= / ?difficulty=. Значения
     * сверяются со словарями SrsDeck::* — мимо словаря фильтр не фильтрует
     * (инъекция невозможна, колонка не участвует).
     *
     * @param  Builder<SrsDeck>  $query
     * @return Builder<SrsDeck>
     */
    private function applyTaxonomyFilters($query, Request $request)
    {
        $filters = $this->activeTaxonomy($request);

        return $query
            ->when($filters['topic'], fn ($q, $v) => $q->where('topic', $v))
            ->when($filters['size'], fn ($q, $v) => $q->where('size_tier', $v))
            ->when($filters['difficulty'], fn ($q, $v) => $q->where('difficulty', $v));
    }

    /**
     * Активные значения фильтров, уже сверенные со словарями (для вью и ссылок).
     *
     * @return array{topic: ?string, size: ?string, difficulty: ?string}
     */
    private function activeTaxonomy(Request $request): array
    {
        $topic = $request->query('topic');
        $size = $request->query('size');
        $difficulty = $request->query('difficulty');

        return [
            'topic' => is_string($topic) && isset(SrsDeck::TOPICS[$topic]) ? $topic : null,
            'size' => is_string($size) && isset(SrsDeck::SIZE_TIERS[$size]) ? $size : null,
            'difficulty' => is_string($difficulty) && isset(SrsDeck::DIFFICULTIES[$difficulty]) ? $difficulty : null,
        ];
    }

    /**
     * @param  Builder<SrsDeck>  $query
     * @return Builder<SrsDeck>
     */
    private function applyLanguageFilter($query, string $lang)
    {
        if ($lang === 'all') {
            return $query;
        }

        if ($lang === 'sa') {
            return $query->where(function ($q) {
                $q->where('language', 'sa')->orWhereNull('language');
            });
        }

        return $query->where('language', $lang);
    }
}
