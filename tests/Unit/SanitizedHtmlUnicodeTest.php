<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\SanitizedHtml;
use PHPUnit\Framework\TestCase;

final class SanitizedHtmlUnicodeTest extends TestCase
{
    public function test_bmp_and_supplementary_characters_survive_the_html_renderer(): void
    {
        $text = 'А धर्मः 😀 𑌅';
        $this->assertSame(
            '<p>'.$text.' <strong>текст</strong></p>',
            html_entity_decode(SanitizedHtml::render('<p>'.$text.' <strong>текст</strong></p>'), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        );
    }

    public function test_supplementary_characters_also_survive_allowed_attribute_values(): void
    {
        $html = SanitizedHtml::render('<img src="/synthetic.png" alt="😀 𑌅" title="А">');
        $decoded = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringContainsString('src="/synthetic.png"', $decoded);
        $this->assertStringContainsString('alt="😀 𑌅"', $decoded);
        $this->assertStringContainsString('title="А"', $decoded);
    }
}
