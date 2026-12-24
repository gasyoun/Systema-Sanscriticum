<?php

namespace Tests\Feature\Support;

use App\Services\Support\Faq\Bm25FaqRetriever;
use App\Services\Support\Faq\FaqCorpusParser;
use Tests\TestCase;

class FaqParserEmptyHeadingTest extends TestCase
{
    public function test_header_only_sections_never_produce_empty_retrieval_citations(): void
    {
        config(['cache.default' => 'array', 'support.faq_rag.heading_weight' => 5]);
        $file = tempnam(sys_get_temp_dir(), 'faq-empty-');
        $this->assertIsString($file);

        try {
            file_put_contents($file, "# Fixture\n## Alpha\n### Zyxheading\n\n### Quuxheading\nSynthetic body.\n");
            $chunks = app(FaqCorpusParser::class)->parseFile($file);
            $this->assertCount(1, $chunks);
            $this->assertSame('alpha/quuxheading', $chunks[0]->chunkId);
            $this->assertSame('Synthetic body.', $chunks[0]->body);
            $retriever = app(Bm25FaqRetriever::class);
            $this->assertSame([], $retriever->retrieve('zyxheading', 3, $file));
            $hits = $retriever->retrieve('quuxheading', 3, $file);
            $this->assertSame(['alpha/quuxheading'], array_column($hits, 'chunk_id'));
            $this->assertSame(['Synthetic body.'], array_column($hits, 'snippet'));
        } finally {
            unlink($file);
        }
    }

    public function test_populated_h2_and_h3_ids_remain_stable_with_empty_neighbors(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'faq-empty-');
        $this->assertIsString($file);

        try {
            file_put_contents($file, "# Fixture\n## Emptyh2\n\n## Validh2\nBody two.\n### Validh3\nBody three.\n### Trailingh3\n  \n");
            $chunks = app(FaqCorpusParser::class)->parseFile($file);
            $this->assertSame(['validh2', 'validh2/validh3'], array_map(static fn ($chunk) => $chunk->chunkId, $chunks));
            $this->assertSame(['Body two.', 'Body three.'], array_map(static fn ($chunk) => $chunk->body, $chunks));
        } finally {
            unlink($file);
        }
    }
}
