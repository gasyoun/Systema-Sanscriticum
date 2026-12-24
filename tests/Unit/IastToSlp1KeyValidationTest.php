<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\CdslLinks;
use App\Support\IastToSlp1;
use PHPUnit\Framework\TestCase;

final class IastToSlp1KeyValidationTest extends TestCase
{
    public function test_unsupported_ascii_is_not_mistaken_for_a_transliterated_phoneme(): void
    {
        foreach (['f', 'q', 'w', 'x', 'z', 'kfzRa', 'devaq', 'Q', 'X'] as $iast) {
            $this->assertNull(IastToSlp1::keyFor($iast), $iast);
            $this->assertSame([], CdslLinks::forIast($iast), $iast);
        }
    }

    public function test_supported_iast_and_upstream_passthrough_are_preserved(): void
    {
        foreach ([
            'ṛ' => 'f', 'ḍ' => 'q', 'ṭ' => 'w', 'ḷ' => 'x', 'ṣ' => 'z',
            'Kṛṣṇa' => 'kfzRa', 'dharma' => 'Darma', 'yoga' => 'yoga',
            'aikha' => 'EKa', 'auṣadhi' => 'OzaDi', 'saṁsāra' => 'saMsAra',
            "a\u{0304}tma\u{0304}" => 'AtmA', '  yoga  ' => 'yoga', 'ḻ' => 'L',
        ] as $iast => $key) {
            $this->assertSame($key, IastToSlp1::keyFor($iast), $iast);
            $this->assertStringContainsString('key='.$key.'&', CdslLinks::forIast($iast)[0]['url']);
        }
        foreach ([null, '', "so'ham", 'rāma rājya', "rāma\u{00A0}kṛṣṇa", "rāma\xFF", 'देव'] as $iast) {
            $this->assertNull(IastToSlp1::keyFor($iast));
        }
        $this->assertSame('fqwxz', IastToSlp1::toSlp1('fqwxz'));
        $this->assertSame("a\u{0304} देव", IastToSlp1::toSlp1("a\u{0304} देव"));
    }
}
