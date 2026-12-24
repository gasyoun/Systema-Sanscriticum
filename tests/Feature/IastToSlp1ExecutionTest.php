<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Dictionary;
use App\Models\DictionaryWord;
use App\Support\IastToSlp1;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IastToSlp1ExecutionTest extends TestCase
{
    use RefreshDatabase;

    public function test_longest_tokens_and_unknown_unicode_keep_their_original_behavior(): void
    {
        $this->assertSame("EKa kz😀\u{0304} ख 𑖪", IastToSlp1::toSlp1("aikha kṣ😀\u{0304} ख 𑖪"));
        $this->assertSame('DaWQSza', IastToSlp1::toSlp1('dhaṭhḍhśṣa'));
        $this->assertSame("a\u{0304}", IastToSlp1::toSlp1("a\u{0304}"));
        $this->assertSame('AtmA', IastToSlp1::keyFor("a\u{0304}tma\u{0304}"));
        $this->assertSame('', IastToSlp1::toSlp1("rāma\xFF"));
        $this->assertSame('', IastToSlp1::toSlp1("\xE0\x80"));
        $this->assertSame('', IastToSlp1::toSlp1(''));
        $this->assertNull(IastToSlp1::keyFor("rāma\u{00A0}kṛṣṇa"));
    }

    public function test_public_dictionary_emits_the_same_key_for_a_normalized_headword_only(): void
    {
        Http::preventStrayRequests();
        $dictionary = Dictionary::create(['name' => 'Тестовый словарь', 'is_active' => true]);
        foreach ([
            'test-audit-single-headword' => "A\u{0304}tma\u{0304}",
            'test-audit-multi-headword' => "rāma\u{00A0}kṛṣṇa",
            'test-audit-bound-unicode-headword' => "-\u{00A0}akṣa",
            'test-audit-bound-internal-separator' => "deva-\u{00A0}datta",
        ] as $slug => $iast) {
            DictionaryWord::create([
                'dictionary_id' => $dictionary->id,
                'slug' => $slug,
                'iast' => $iast,
                'translation' => 'Синтетическое толкование',
            ]);
        }

        $response = $this->get('/slovar/test-audit-single-headword')->assertOk();
        $response->assertSee('MWScan/2020/web/webtc/indexcaller.php?key=AtmA&amp;', false)
            ->assertSee('PWGScan/2020/web/webtc/indexcaller.php?key=AtmA&amp;', false);

        $this->get('/slovar/test-audit-multi-headword')->assertOk()
            ->assertDontSee('indexcaller.php');

        $this->get('/slovar/test-audit-bound-unicode-headword')->assertOk()
            ->assertSee('MWScan/2020/web/webtc/indexcaller.php?key=akza&amp;', false)
            ->assertSee('PWGScan/2020/web/webtc/indexcaller.php?key=akza&amp;', false);

        $this->get('/slovar/test-audit-bound-internal-separator')->assertOk()
            ->assertDontSee('indexcaller.php');
    }
}
