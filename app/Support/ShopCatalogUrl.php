<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Каталог /online: словесные пути вместо query string (H3xxx — /online?cat[0]=3
 * читался как плохой SEO-слаг). Один канонический путь на состояние фильтров:
 * facet-пары в фиксированном порядке, категории — через categories.slug
 * (уже есть, ASCII), преподаватель и обычный поиск — текст с '-' вместо
 * пробелов. Необратимые поисковые строки используют poisk-tekst;
 * существующий poisk по-прежнему читает дефисы как пробелы.
 */
class ShopCatalogUrl
{
    public const FACET_ORDER = ['kategoriya', 'format', 'uroven', 'prepodavatel', 'poisk'];

    public const EXACT_SEARCH = 'poisk-tekst';

    /**
     * Разбирает хвост /online/{facets} на сырые значения по ключу.
     * Неизвестный ключ или нечётное число сегментов — null (роут отдаёт 404,
     * не тихо съезжает на пустой каталог).
     *
     * @return array<string, string>|null
     */
    public static function parse(string $facets, bool $allowExactSearch = false): ?array
    {
        $segments = array_values(array_filter(explode('/', trim($facets, '/')), fn ($s) => $s !== ''));

        if (count($segments) === 0 || count($segments) % 2 !== 0) {
            return null;
        }

        $result = [];
        for ($i = 0; $i < count($segments); $i += 2) {
            $key = $segments[$i];
            $value = $segments[$i + 1];

            if ($allowExactSearch && $key === self::EXACT_SEARCH) {
                if (! preg_match('/^[A-Za-z0-9_-]+$/D', $value)) {
                    return null;
                }
                $decoded = base64_decode(strtr($value, '-_', '+/'), true);
                if ($decoded === false || ! mb_check_encoding($decoded, 'UTF-8') || self::encodeExactSearch($decoded) !== $value) {
                    return null;
                }
                $value = $decoded;
            } elseif (! in_array($key, self::FACET_ORDER, true)) {
                return null;
            }

            if (array_key_exists($key, $result) || $value === '') {
                return null;
            }

            $result[$key] = $value;
        }

        if (isset($result['poisk'], $result[self::EXACT_SEARCH])) {
            return null;
        }

        return $result;
    }

    /**
     * Канонический путь /online[/...] в фиксированном порядке FACET_ORDER —
     * одно состояние фильтров всегда даёт один и тот же URL, независимо от
     * порядка кликов.
     *
     * @param  string[]  $categorySlugs
     */
    public static function build(
        array $categorySlugs = [],
        string $format = '',
        string $level = '',
        ?string $teacherName = null,
        ?string $search = null,
    ): string {
        $facets = [];

        $categorySlugs = array_values(array_unique(array_filter($categorySlugs, fn ($s) => $s !== '')));
        if ($categorySlugs !== []) {
            sort($categorySlugs);
            $facets['kategoriya'] = implode(',', $categorySlugs);
        }

        if ($format !== '') {
            $facets['format'] = $format;
        }

        if ($level !== '') {
            $facets['uroven'] = $level;
        }

        if ($teacherName !== null && $teacherName !== '') {
            $facets['prepodavatel'] = self::encodeWords($teacherName);
        }

        if ($search !== null && $search !== '') {
            $legacy = self::encodeWords($search);
            // Keep existing readable links whenever the legacy format round-trips.
            if (self::decodeWords($legacy) === $search
                && strpbrk($legacy, '/?#%\\') === false
                && ! in_array($legacy, ['.', '..'], true)) {
                $facets['poisk'] = $legacy;
            } else {
                $facets[self::EXACT_SEARCH] = self::encodeExactSearch($search);
            }
        }

        if ($facets === []) {
            return '/online';
        }

        $path = '/online';
        foreach ([...self::FACET_ORDER, self::EXACT_SEARCH] as $key) {
            if (isset($facets[$key])) {
                $path .= '/'.$key.'/'.$facets[$key];
            }
        }

        return $path;
    }

    /** Unpadded base64url keeps exact UTF-8 in one path segment, even with slashes. */
    private static function encodeExactSearch(string $search): string
    {
        return rtrim(strtr(base64_encode($search), '+/', '-_'), '=');
    }

    /** Пробелы -> '-' для пути; лишние пробелы схлопываются. Кириллица не трогается. */
    public static function encodeWords(string $raw): string
    {
        return str_replace(' ', '-', trim(preg_replace('/\s+/u', ' ', $raw) ?? ''));
    }

    /** Обратное к encodeWords(). Единственная потеря — дефис внутри исходного текста. */
    public static function decodeWords(string $segment): string
    {
        return str_replace('-', ' ', $segment);
    }
}
