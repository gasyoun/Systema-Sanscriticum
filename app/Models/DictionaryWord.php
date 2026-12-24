<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Normalizer;

class DictionaryWord extends Model
{
    use HasFactory;

    protected $fillable = [
        'dictionary_id',
        'devanagari',
        'iast',
        'cyrillic',
        'slug',
        'wikidata_qid',
        'is_indexable',
        'translation',
        'page',
    ];

    protected $casts = [
        'is_indexable' => 'boolean',
    ];

    /** Автоматически проставляем slug при сохранении, если он пуст (новые/правленые слова). */
    protected static function booted(): void
    {
        static::saving(function (self $word): void {
            if (blank($word->slug)) {
                $word->slug = self::makeHeadwordSlug($word->iast, $word->cyrillic, $word->devanagari) ?: null;
            }
        });
    }

    // Обратная связь: Каждое слово принадлежит какому-то одному словарю
    public function dictionary()
    {
        return $this->belongsTo(Dictionary::class);
    }

    public function scopeWhereLiteralSubstring(Builder $query, string $term): Builder
    {
        $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        return $query->where(static function (Builder $query) use ($pattern): void {
            $query->whereRaw("devanagari LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("iast LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("cyrillic LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("translation LIKE ? ESCAPE '!'", [$pattern]);
        });
    }

    /**
     * Per-HEADWORD url slug (decision D3): built from IAST (ASCII-friendly), falling
     * back to cyrillic then a light devanagari transliteration. Two rows with the same
     * headword yield the same slug, so they collapse onto one canonical /slovar/{slug}.
     */
    public static function makeHeadwordSlug(?string $iast, ?string $cyrillic = null, ?string $devanagari = null): string
    {
        foreach ([$iast, $cyrillic] as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '') {
                $slug = Str::slug($candidate);
                if ($slug !== '') {
                    return $slug;
                }
            }
        }

        // Devanagari has no ASCII slug via Str::slug; last-resort stable key off its codepoints.
        $devanagari = trim((string) $devanagari);
        if ($devanagari !== '') {
            return 'dev-'.substr(md5($devanagari), 0, 12);
        }

        return '';
    }

    /**
     * Best human-readable headword for display / JSON-LD `name`: prefer IAST, then
     * Devanagari, then Cyrillic.
     */
    public function headword(): string
    {
        foreach ([$this->iast, $this->devanagari, $this->cyrillic, $this->slug] as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * Stable key for choosing a spelling within a shared legacy URL. Ignore paired
     * source-editor slashes and Unicode composition, but keep length marks and hyphens.
     */
    public function headwordVariantKey(): string
    {
        $word = $this->headword();
        if (strlen($word) > 2 && str_starts_with($word, '/') && str_ends_with($word, '/')) {
            $word = trim(substr($word, 1, -1));
        }

        $normal = Normalizer::normalize(mb_strtolower($word), Normalizer::FORM_C);

        return substr(hash('sha256', $normal ?: $word), 0, 20);
    }

    /**
     * Whether THIS page may be indexed. Wave 0 (`index_enabled` = false) → always
     * false. Once enabled, gated by the curated-core quality bar (decisions D1/D2):
     * the translation must clear `min_translation_length` AND, while `curated_only`
     * is on, the row must be on the curated allowlist (`is_indexable` = true, fed by
     * `dictionary:mark-core-indexable` from «Сборное ядро» / DCS-attested).
     */
    public function isIndexable(): bool
    {
        if (! config('dictionary_seo.index_enabled', false)) {
            return false; // Wave 0 — everything noindex,follow
        }

        $minLen = (int) config('dictionary_seo.gate.min_translation_length', 40);
        if (Str::length(trim((string) $this->translation)) < $minLen) {
            return false;
        }

        // Curated allowlist gate (D1): index only the reviewed core. Default-closed —
        // an unmarked row stays noindex even with the master switch on.
        if (config('dictionary_seo.gate.curated_only', true)) {
            return (bool) $this->is_indexable;
        }

        return true;
    }
}
