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

    public function test_target_inside_another_word_is_not_highlighted(): void
    {
        $sentence = "ko 'rthaḥ putreṇa jātena yo na vidvān na dhārmikaḥ";
        $html = RecallContext::html(['sentence' => $sentence, 'target' => 'na']);

        $this->assertStringNotContainsString('jāte<mark', $html);
        $this->assertStringContainsString('jātena yo <mark', $html);
        $this->assertStringContainsString('>na</mark> vidvān', $html);
        $this->assertSame(1, substr_count($html, '<mark'));
        $this->assertStringNotContainsString('<mark', RecallContext::html(['sentence' => 'jātena', 'target' => 'na']));
    }
}
