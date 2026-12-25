<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Faq;

use App\Services\Support\Faq\Bm25FaqRetriever;
use App\Services\Support\Faq\FaqCorpusParser;
use App\Services\Support\Faq\RuTextNormalizer;
use Illuminate\Cache\ArrayStore;
use Normalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RuTextNormalizerCanonicalFoldTest extends TestCase
{
    #[DataProvider('equivalentForms')]
    public function test_canonical_unicode_forms_share_the_existing_fold_and_tokens(
        string $canonical,
        string $decomposed,
        string $expectedFold,
        array $expectedTokens,
    ): void {
        $normalizer = new RuTextNormalizer;
        $retriever = new Bm25FaqRetriever(new FaqCorpusParser, $normalizer);

        $this->assertSame($expectedFold, $normalizer->fold($canonical));
        $this->assertSame($expectedFold, $normalizer->fold($decomposed));
        $this->assertSame($expectedTokens, $retriever->tokenize($canonical));
        $this->assertSame($expectedTokens, $retriever->tokenize($decomposed));
    }

    public static function equivalentForms(): array
    {
        return [
            'Russian breve' => ['Йога', "И\u{0306}ога", 'йога', ['йога']],
            'Russian diaeresis and breve' => ['учёный', "уче\u{0308}ныи\u{0306}", 'ученый', ['учен']],
            'existing yo fold and case' => ['ЕЩЁ', "ЕЩЕ\u{0308}", 'еще', ['еще']],
            'word-final breve' => ['май', "маи\u{0306}", 'май', ['май']],
            'IAST acute and macron' => ['śivāya', "s\u{0301}iva\u{0304}ya", 'śivāya', ['śivāya']],
            'ASCII' => ['ASCII 123', 'ASCII 123', 'ascii 123', ['ascii', '123']],
        ];
    }

    public function test_synthetic_faq_scores_match_in_both_query_and_corpus_directions(): void
    {
        // Only the test application's array cache and explicitly named invented files.
        $this->assertInstanceOf(ArrayStore::class, app('cache')->store()->getStore());
        config(['support.faq_rag.heading_weight' => 5]);
        $retriever = new Bm25FaqRetriever(new FaqCorpusParser);
        $canonical = "## Alpha\n### Target\nЙога учёный śivāya\n### Other\nмай\n";
        $query = 'Йога учёный śivāya';
        $first = tempnam(sys_get_temp_dir(), 'faq-nfc-');
        $second = tempnam(sys_get_temp_dir(), 'faq-nfd-');
        try {
            file_put_contents($first, $canonical);
            file_put_contents($second, Normalizer::normalize($canonical, Normalizer::FORM_D));
            $decomposed = Normalizer::normalize($query, Normalizer::FORM_D);
            $expected = ['alpha/target' => 2.0043];
            $ordinary = ['alpha/other' => 1.3525];

            $this->assertSame($expected, array_column($retriever->retrieve($query, 3, $first), 'score', 'chunk_id'));
            $this->assertSame($ordinary, array_column($retriever->retrieve('other', 3, $first), 'score', 'chunk_id'));
            $this->assertSame($expected, array_column($retriever->retrieve($decomposed, 3, $first), 'score', 'chunk_id'));
            $this->assertSame($expected, array_column($retriever->retrieve($query, 3, $second), 'score', 'chunk_id'));
            $this->assertSame($expected, array_column($retriever->retrieve($decomposed, 3, $second), 'score', 'chunk_id'));
            $this->assertSame($ordinary, array_column($retriever->retrieve('other', 3, $second), 'score', 'chunk_id'));
        } finally {
            unlink($first);
            unlink($second);
        }

        $this->assertNotSame($retriever->tokenize('śiva'), $retriever->tokenize('siva'));
        $this->assertNotSame($retriever->tokenize('йога'), $retriever->tokenize('иога'));
    }
}
