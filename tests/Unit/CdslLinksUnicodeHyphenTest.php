<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\CdslLinks;
use PHPUnit\Framework\TestCase;

final class CdslLinksUnicodeHyphenTest extends TestCase
{
    public function test_typographic_hyphens_preserve_cdsl_links_and_slp1_keys(): void
    {
        foreach ([
            'deva-datta' => 'devadatta',
            '-akṣa' => 'akza',
            'sam-' => 'sam',
            "/\u{202F}deva-datta\u{2009}/" => 'devadatta',
        ] as $ascii => $key) {
            $links = CdslLinks::forIast($ascii);
            $this->assertSame(['mw', 'pwg'], array_column($links, 'code'), $ascii);
            foreach ($links as $link) {
                parse_str((string) parse_url($link['url'], PHP_URL_QUERY), $query);
                $this->assertSame(['key' => $key, 'input' => 'slp1', 'filter' => 'roman'], $query, $ascii);
            }

            foreach (["\u{2010}", "\u{2011}"] as $hyphen) {
                $iast = str_replace('-', $hyphen, $ascii);
                $this->assertSame($links, CdslLinks::forIast($iast), $iast);
            }
        }
    }

    public function test_other_punctuation_and_empty_stems_are_not_accepted(): void
    {
        foreach (["deva\u{2013}datta", "deva\u{2014}datta", "deva\u{2212}datta", "so'ham", 'deva datta', "\u{2011}"] as $iast) {
            $this->assertSame([], CdslLinks::forIast($iast), $iast);
        }
    }

    public function test_hyphen_removal_trims_newly_exposed_unicode_boundary_spaces_only(): void
    {
        foreach ([
            "-\u{00A0}akṣa" => '- akṣa',
            "sam\u{202F}-" => 'sam -',
            "\u{2010}\u{2009}akṣa" => '-akṣa',
            "sam\u{00A0}\u{2011}" => 'sam-',
            "/\u{202F}-\u{00A0}akṣa\u{2009}/" => '-akṣa',
            "-\u{00A0}akṣa, anya" => '-akṣa',
        ] as $iast => $control) {
            $expected = CdslLinks::forIast($control);
            $this->assertSame(['mw', 'pwg'], array_column($expected, 'code'), $control);
            $this->assertSame($expected, CdslLinks::forIast($iast), $iast);
        }

        foreach ([
            'deva datta',
            "deva\u{00A0}datta",
            "deva-\u{00A0}datta",
            "deva \u{2011} datta",
            "deva\u{2013}datta",
            "so\u{2019}ham",
            "so'ham",
            "\u{2011}\u{00A0}-",
            "\u{00A0}",
        ] as $iast) {
            $this->assertSame([], CdslLinks::forIast($iast), $iast);
        }
    }
}
