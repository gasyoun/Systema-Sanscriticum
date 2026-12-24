<?php

namespace Tests\Unit\Srs;

use App\Support\RecallContext;
use PHPUnit\Framework\TestCase;

class RecallContextTest extends TestCase
{
    public function test_first_iast_match_is_highlighted_and_surrounding_text_stays_escaped(): void
    {
        $html = RecallContext::html(['sentence' => 'śrī & sītā & sītā', 'target' => 'sītā']);
        $this->assertStringContainsString('śrī &amp; <mark', $html);
        $this->assertStringContainsString('>sītā</mark> &amp; sītā</span>', $html);
    }

    public function test_target_is_found_in_the_sentence_not_in_an_html_entity(): void
    {
        $fields = ['sentence' => 'śrī & a', 'target' => 'a'];
        $html = RecallContext::html($fields);
        $this->assertStringContainsString('śrī &amp; <mark', $html);
        $this->assertStringContainsString('>a</mark></span>', $html);
        $fields['target'] = 'amp';
        $this->assertStringNotContainsString('<mark', RecallContext::html($fields));
    }
}
