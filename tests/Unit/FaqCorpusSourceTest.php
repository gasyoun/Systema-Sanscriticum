<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Support\Faq\Bm25FaqRetriever;
use App\Services\Support\Faq\FaqCorpusParser;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

final class FaqCorpusSourceTest extends TestCase
{
    public function test_explicit_corpus_citations_keep_the_actual_source_on_cold_and_warm_reads(): void
    {
        config(['cache.default' => 'array']);
        $directory = storage_path('framework/testing/synthetic-faq-source-'.uniqid());
        $this->assertTrue(mkdir($directory, 0700, true));
        $configured = $directory.'/configured.md';
        $alternate = $directory.'/alternate.md';
        try {
            $headings = "## Раздел\n### Тема\n";
            $configuredText = 'Санскрит изучают по грамматике.';
            $alternateText = 'Санскрит изучают в синтетическом примере.';
            file_put_contents($configured, $headings.$configuredText."\n");
            file_put_contents($alternate, $headings.$alternateText."\n");
            config(['support.faq_rag.path' => $configured]);

            // A previous parser cached the alternate body under its path but with the wrong source.
            $oldKey = 'support.faq_rag.chunks.v1:'.filemtime($alternate).':'.md5($alternate);
            $oldRows = [[
                'chunk_id' => 'раздел/тема',
                'heading_path' => ['Раздел', 'Тема'],
                'title' => 'Тема',
                'body' => $alternateText,
                'source' => 'configured.md',
            ]];
            Cache::put($oldKey, $oldRows, 600);

            $parser = app(FaqCorpusParser::class);
            $retriever = app(Bm25FaqRetriever::class);
            $default = $retriever->retrieve('санскрит', 1)[0];
            $direct = $parser->parseFile($alternate)[0]->toCitation();
            $cold = $retriever->retrieve('санскрит', 1, $alternate)[0];
            $warm = $retriever->retrieve('санскрит', 1, $alternate)[0];

            $this->assertSame('раздел/тема', $default['chunk_id']);
            $this->assertSame($configuredText, $default['snippet']);
            $this->assertSame('раздел/тема', $direct['chunk_id']);
            $this->assertSame(['Раздел', 'Тема'], $direct['heading_path']);
            $this->assertSame($alternateText, $direct['snippet']);
            $this->assertSame($direct['chunk_id'], $cold['chunk_id']);
            $this->assertSame($direct['snippet'], $cold['snippet']);
            $this->assertSame($cold, $warm);
            $this->assertSame([
                'configured.md', 'alternate.md', 'alternate.md', 'alternate.md',
            ], [$default['source'], $direct['source'], $cold['source'], $warm['source']]);
            $this->assertSame($oldRows, Cache::get($oldKey));
        } finally {
            @unlink($configured);
            @unlink($alternate);
            @rmdir($directory);
        }
    }
}
