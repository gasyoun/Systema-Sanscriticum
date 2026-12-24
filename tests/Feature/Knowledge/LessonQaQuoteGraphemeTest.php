<?php

declare(strict_types=1);

namespace Tests\Feature\Knowledge;

use App\Models\Course;
use App\Models\Lesson;
use App\Services\Bot\LessonQaService;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\TestCase;

class LessonQaQuoteGraphemeTest extends TestCase
{
    /** Render only already-prepared synthetic text, never call AI or send a message. */
    private function renderQuote(string $text): string
    {
        config([
            'knowledge.lesson.max_quotes' => 1,
            'knowledge.lesson.quote_chars' => 80,
        ]);

        $lesson = new Lesson;
        $lesson->forceFill(['id' => 999, 'title' => 'Синтетический & <урок>']);
        $lesson->setRelation('course', new Course(['slug' => 'fixture-rupa']));

        // render() is pure and does not use either constructor dependency.
        $service = (new ReflectionClass(LessonQaService::class))->newInstanceWithoutConstructor();

        $rendered = $service->render('Синтетический ответ.', [
            ['lesson' => $lesson, 'chunk' => (object) ['start_seconds' => 75, 'text' => $text]],
            ['lesson' => $lesson, 'chunk' => (object) ['start_seconds' => 100, 'text' => 'Не показывать вторую цитату.']],
        ]);
        $this->assertStringContainsString('Синтетический ответ.', $rendered);
        $this->assertStringContainsString('Синтетический &amp; &lt;урок&gt; — 01:15', $rendered);
        $this->assertStringContainsString("href='".e(route('student.lesson', ['fixture-rupa', 999]))."'".'>открыть урок', $rendered);
        $this->assertStringNotContainsString('Не показывать вторую цитату.', $rendered);
        $this->assertSame(1, preg_match('/<i>(.*?)<\/i>/us', $rendered, $match));

        $decoded = html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
        $this->assertSame(e($decoded), $match[1]);

        return $decoded;
    }

    public static function graphemes(): array
    {
        return [
            'decomposed IAST macron' => ["a\u{0304}"],
            'Devanagari vowel sign' => ['का'],
        ];
    }

    #[DataProvider('graphemes')]
    public function test_incomplete_grapheme_is_not_quoted_as_a_different_form(string $grapheme): void
    {
        $prefix = str_repeat('x', 78).' ';
        $quote = $this->renderQuote($prefix.$grapheme.' synthetic continuation');
        $this->assertSame(rtrim($prefix).'…', $quote);
        $this->assertLessThanOrEqual(81, mb_strlen($quote));
    }

    #[DataProvider('graphemes')]
    public function test_complete_grapheme_at_the_old_limit_is_kept_verbatim(string $grapheme): void
    {
        $prefix = str_repeat('x', 77).' ';
        $text = $prefix.$grapheme;
        $this->assertSame(80, mb_strlen($text));
        $this->assertSame($text, $this->renderQuote($text));
        $quote = $this->renderQuote($text.' synthetic continuation');
        $this->assertSame($text.'…', $quote);
        $this->assertSame(81, mb_strlen($quote));
    }

    public function test_plain_text_cap_whitespace_and_html_escaping_remain_unchanged(): void
    {
        $this->assertSame(str_repeat('x', 80).'…', $this->renderQuote(str_repeat('x', 81)));
        $this->assertSame(str_repeat('x', 79).'ā…', $this->renderQuote(str_repeat('x', 79).'ā continuation'));
        $this->assertSame(str_repeat('x', 79).'😀…', $this->renderQuote(str_repeat('x', 79).'😀 continuation'));
        $this->assertSame('one & <two>', $this->renderQuote("  one \t &  <two>  "));
    }
}
