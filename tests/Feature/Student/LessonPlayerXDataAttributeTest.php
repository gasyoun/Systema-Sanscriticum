<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LessonPlayerXDataAttributeTest extends TestCase
{
    use RefreshDatabase;

    public function test_lesson_player_state_survives_html_parsing(): void
    {
        $lesson = Lesson::factory()->for(Course::factory())->free()->create([
            'video_url' => null,
            'youtube_url' => null,
            'rutube_url' => null,
        ]);

        $html = $this->actingAs(User::factory()->create())
            ->get(route('student.lesson', [$lesson->course->slug, $lesson->id]))
            ->assertOk()
            ->getContent();

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $scope = (new DOMXPath($document))->query('//*[@data-lesson-ai-scope]');
        $this->assertSame(1, $scope->count());

        $xData = $scope->item(0)->getAttribute('x-data');
        $this->assertStringContainsString('escapeHtml(text)', $xData);
        $this->assertStringContainsString('seekTo(sec)', $xData);
        $this->assertStringContainsString('resumePlayback()', $xData);
        $this->assertStringContainsString(".replace(/&/g, '\\x26amp;')", $xData);
        $this->assertStringContainsString(".replace(/\\x22/g, '\\x26quot;')", $xData);
        $this->assertStringNotContainsString('seekTo(sec)', $document->textContent);
    }
}
