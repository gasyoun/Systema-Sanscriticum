<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use Tests\TestCase;

class LessonTranscriptHighlightEscapeTest extends TestCase
{
    public function test_lesson_transcript_highlight_escapes_html_before_x_html(): void
    {
        $blade = (string) file_get_contents(resource_path('views/student/lesson.blade.php'));

        $this->assertStringContainsString('escapeHtml(text)', $blade);
        $this->assertStringContainsString('const escaped = this.escapeHtml(text);', $blade);
        $this->assertStringContainsString("x-html=\"highlight({{ json_encode(\$sentence['text'], JSON_UNESCAPED_UNICODE) }})\"", $blade);
        $this->assertDoesNotMatchRegularExpression(
            '/highlight\(text\) \{\s*if \(this\.searchQuery === \'\'\) return text;/',
            $blade
        );
    }
}
