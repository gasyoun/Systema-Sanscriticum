<?php

namespace App\Http\Controllers;

use App\Support\SearchIndexBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * H7590 — страница полных результатов глобального поиска.
 *
 * Канонический URL — path-style /poisk/{q} (вердикт MG 01-11-2026:
 * query-string плох для SEO); GET /poisk?q=… из no-JS-формы редиректится
 * сюда же 301-м. Запрос со слешем остаётся в ?q=: %2F в path-сегменте
 * декодируется до матчинга маршрута.
 *
 * Корпус — SearchIndexBuilder::build(), тот же, что у клиентского индекса
 * шапки: выдача дропдауна и полная страница видят одинаковые данные.
 * Фильтрация — mb_stripos по title/hint: регистронезависимо для кириллицы
 * на любом драйвере (LIKE на sqlite ASCII-only).
 */
class SearchController extends Controller
{
    public function form(Request $request)
    {
        // No-JS форма шлёт GET /poisk?q=… — отдаём канонический path-style.
        $query = $request->query('q', '');
        $q = is_string($query) ? trim($query) : '';

        if ($q === '') {
            return view('search.form');
        }

        // Browsers resolve literal dot segments before sending the request.
        if (str_contains($q, '/') || $q === '.' || $q === '..') {
            return $this->results($request, $q);
        }

        return $this->canonicalRedirect($q);
    }

    public function results(Request $request, string $q)
    {
        $q = trim($q);

        if ($q === '') {
            return redirect()->route('search.form');
        }

        $searchQuery = $this->normalizeSearchText($q);
        $terms = preg_split('/[\s\p{Z}]+/u', $searchQuery, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $matched = collect(app(SearchIndexBuilder::class)->build())
            ->filter(fn (array $item): bool => $this->matches($item, $searchQuery) || $this->matchesCourseTerms($item, $terms));

        return view('search.results', [
            'q' => $q,
            'courses' => $matched->filter(fn (array $item) => $item['type'] === 'курс')->values(),
            'teachers' => $matched->filter(fn (array $item) => $item['type'] === 'преподаватель')->values(),
            'articles' => $matched->filter(fn (array $item) => $item['type'] === 'статья')->values(),
        ]);
    }

    protected function matches(array $item, string $q): bool
    {
        foreach (['title', 'hint'] as $field) {
            $haystack = $item[$field] ?? null;
            if (is_string($haystack) && $haystack !== '' && mb_stripos($this->normalizeSearchText($haystack), $q) !== false) {
                return true;
            }
        }

        return false;
    }

    private function normalizeSearchText(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            return \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
        }

        return $text;
    }

    /** @param  list<string>  $terms */
    private function matchesCourseTerms(array $item, array $terms): bool
    {
        if ($item['type'] !== 'курс' || empty($item['hint']) || count($terms) < 2) {
            return false;
        }

        foreach ($terms as $term) {
            if (! $this->matches($item, $term)) {
                return false;
            }
        }

        return true;
    }

    protected function canonicalRedirect(string $q): RedirectResponse
    {
        return redirect()->to('/poisk/'.rawurlencode($q), 301);
    }
}
