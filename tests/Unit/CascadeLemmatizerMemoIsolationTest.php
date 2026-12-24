<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Nlp\CascadeLemmatizer;
use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class CascadeLemmatizerMemoIsolationTest extends TestCase
{
    private mixed $previousCache;

    private Repository $cache;

    /** @var list<string> */
    private array $fixtures = [];

    protected function setUp(): void
    {
        parent::setUp();
        CascadeLemmatizer::flush();
        $this->assertInstanceOf(ArrayStore::class, Cache::store()->getStore());
        $this->previousCache = Cache::getFacadeRoot();
        // Track the real cache repository's calls on a private in-memory store.
        $this->cache = new class(new ArrayStore) extends Repository
        {
            public array $rememberedKeys = [];

            public function rememberForever($key, Closure $callback)
            {
                $this->rememberedKeys[] = $key;

                return parent::rememberForever($key, $callback);
            }
        };
        Cache::swap($this->cache);
    }

    protected function tearDown(): void
    {
        CascadeLemmatizer::flush();
        Cache::swap($this->previousCache);
        foreach ($this->fixtures as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    private function fixture(string $lemma, string $pos): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cascade-fixture-');
        $this->assertNotFalse($path);
        $this->fixtures[] = $path;
        file_put_contents($path, json_encode(['entries' => [
            'dharma' => ['lemma' => $lemma, 'pos' => $pos],
        ]], JSON_THROW_ON_ERROR));

        return $path;
    }

    private function cacheKey(string $path): string
    {
        return 'cascade_lemmatizer_dcs:'.hash('sha256', $path).':'.filemtime($path);
    }

    public function test_configured_tables_are_isolated_and_the_memo_remains_one_entry(): void
    {
        $a = $this->fixture('fixture-a', 'NOUN');
        $b = $this->fixture('fixture-b', 'VERB');
        $first = new CascadeLemmatizer(dcsPath: $a);
        $second = new CascadeLemmatizer(dcsPath: $b);
        $expectedA = ['lemma' => 'fixture-a', 'stage' => 'dcs', 'confidence' => 0.9, 'pos' => 'NOUN'];
        $expectedB = ['lemma' => 'fixture-b', 'stage' => 'dcs', 'confidence' => 0.9, 'pos' => 'VERB'];
        $keyA = $this->cacheKey($a);
        $keyB = $this->cacheKey($b);

        $this->assertSame($expectedA, $first->lemmatize('dharma'));
        $this->assertSame($expectedA, $first->lemmatize(' DHARMA '));
        $this->assertSame([$keyA], $this->cache->rememberedKeys);

        $this->assertSame($expectedB, $second->lemmatize('dharma'));
        $this->assertSame($expectedB, $second->lemmatize('dharma'));
        $this->assertSame([$keyA, $keyB], $this->cache->rememberedKeys);

        $this->assertSame($expectedA, $first->lemmatize('dharma'));
        $this->assertSame([$keyA, $keyB, $keyA], $this->cache->rememberedKeys);

        CascadeLemmatizer::flush();
        $this->assertSame($expectedA, $first->lemmatize('dharma'));
        $this->assertSame([$keyA, $keyB, $keyA, $keyA], $this->cache->rememberedKeys);
    }

    public function test_missing_source_does_not_poison_a_valid_source_or_mask_fallbacks(): void
    {
        $missing = $this->fixture('missing-fixture', 'NOUN');
        unlink($missing);
        $vidyut = $this->fixture('fixture-vidyut', 'NOUN');
        $heritage = $this->fixture('fixture-heritage', 'VERB');
        $dcs = $this->fixture('fixture-dcs', 'NOUN');
        $fallback = new CascadeLemmatizer(dcsPath: $missing, vidyutPath: $vidyut, heritagePath: $heritage);
        $main = new CascadeLemmatizer(dcsPath: $dcs, vidyutPath: $vidyut, heritagePath: $heritage);
        $last = new CascadeLemmatizer(dcsPath: $missing, heritagePath: $heritage);
        $expectedVidyut = ['lemma' => 'fixture-vidyut', 'stage' => 'vidyut', 'confidence' => 0.7, 'pos' => 'NOUN'];
        $expectedDcs = ['lemma' => 'fixture-dcs', 'stage' => 'dcs', 'confidence' => 0.9, 'pos' => 'NOUN'];
        $expectedHeritage = ['lemma' => 'fixture-heritage', 'stage' => 'heritage', 'confidence' => 0.6, 'pos' => 'VERB'];

        $this->assertSame($expectedVidyut, $fallback->lemmatize('dharma'));
        $this->assertSame([], $this->cache->rememberedKeys);
        $this->assertSame($expectedDcs, $main->lemmatize('dharma'));
        $this->assertSame($expectedVidyut, $fallback->lemmatize('dharma'));
        $this->assertSame($expectedHeritage, $last->lemmatize('dharma'));
        $this->assertSame($expectedDcs, $main->lemmatize('dharma'));
        $this->assertSame([$this->cacheKey($dcs)], $this->cache->rememberedKeys);
        $this->assertNull($main->lemmatize('unknown-fixture'));
    }
}
