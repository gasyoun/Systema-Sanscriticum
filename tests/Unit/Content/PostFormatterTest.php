<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use App\Services\Content\PostFormatter;
use PHPUnit\Framework\TestCase;

class PostFormatterTest extends TestCase
{
    public function test_editor_marks_become_telegram_tags(): void
    {
        $html = '<p><strong>Ж</strong> <em>К</em> <u>П</u> <s>З</s> <mark>спойлер</mark> <code>x=1</code></p>';

        $this->assertSame(
            '<b>Ж</b> <i>К</i> <u>П</u> <s>З</s> <tg-spoiler>спойлер</tg-spoiler> <code>x=1</code>',
            PostFormatter::toTelegramHtml($html)
        );
    }

    public function test_paragraphs_breaks_quote_and_link(): void
    {
        $html = '<p>Первая строка<br>вторая</p><p></p><blockquote><p>Цитата</p></blockquote>'
            .'<p>Курс <a href="https://samskrte.ru/c?a=1&b=2" target="_blank" rel="noopener">здесь</a></p>';

        $this->assertSame(
            "Первая строка\nвторая\n\n<blockquote>Цитата</blockquote>\n\n"
            .'Курс <a href="https://samskrte.ru/c?a=1&amp;b=2">здесь</a>',
            PostFormatter::toTelegramHtml($html)
        );
        $this->assertSame(
            "Первая строка\nвторая\n\nЦитата\n\nКурс здесь (https://samskrte.ru/c?a=1&b=2)",
            PostFormatter::toPlain($html)
        );
    }

    // 07-11-2026: абзацы разделяет пустая строка (пост не идёт «простынёй»),
    // <br> внутри абзаца — одиночный перенос, пустые абзацы не множат отступ.
    public function test_paragraphs_are_separated_by_a_blank_line(): void
    {
        $html = '<p>Раз<br>строка</p><p>Два</p><p></p><p></p><p>Три</p>';

        $this->assertSame("Раз\nстрока\n\nДва\n\nТри", PostFormatter::toTelegramHtml($html));
        $this->assertSame("Раз\nстрока\n\nДва\n\nТри", PostFormatter::toPlain($html));
    }

    public function test_text_special_chars_are_escaped_for_telegram(): void
    {
        $this->assertSame('a &lt; b &amp; c', PostFormatter::toTelegramHtml('<p>a &lt; b &amp; c</p>'));
        $this->assertSame('a < b & c', PostFormatter::toPlain('<p>a &lt; b &amp; c</p>'));
    }

    public function test_unsafe_links_and_unknown_tags_are_dropped(): void
    {
        $html = '<h2>Заголовок</h2><p><a href="javascript:alert(1)">тык</a><span style="color:red">цвет</span><script>x()</script></p>';

        $this->assertSame("<b>Заголовок</b>\nтыкцвет", PostFormatter::toTelegramHtml($html));
    }

    public function test_lists_and_code_block(): void
    {
        $html = '<ul><li><p>раз</p></li><li><p>два</p></li></ul><ol><li><p>а</p></li><li><p>б</p></li></ol><pre><code>if a &lt; b:</code></pre>';

        $this->assertSame("• раз\n• два\n1. а\n2. б\n<pre>if a &lt; b:</pre>", PostFormatter::toTelegramHtml($html));
    }

    public function test_legacy_plain_text_slot(): void
    {
        $plain = "«Наши учителя»: Гасунс.\nСтраница: https://samskrte.ru/t <3";

        $this->assertSame("«Наши учителя»: Гасунс.\nСтраница: https://samskrte.ru/t &lt;3", PostFormatter::toTelegramHtml($plain));
        $this->assertSame($plain, PostFormatter::toPlain($plain));
    }

    public function test_legacy_plain_text_becomes_editor_paragraphs(): void
    {
        $this->assertSame('<p>раз &lt;3</p><p></p><p>два</p>', PostFormatter::toEditorHtml("раз <3\n\nдва"));
        $this->assertSame('<p>уже HTML</p>', PostFormatter::toEditorHtml('<p>уже HTML</p>'));
        $this->assertSame("раз &lt;3\n\nдва", PostFormatter::toTelegramHtml(PostFormatter::toEditorHtml("раз <3\n\nдва")));
    }

    public function test_telegram_length_counts_visible_utf16(): void
    {
        // эмодзи 🙏 = 2 UTF-16 units; URL ссылки в длину не входит.
        $this->assertSame(7, PostFormatter::telegramLength('<p><strong>ом</strong> <a href="https://samskrte.ru">ok</a>🙏</p>'));
    }

    public function test_plain_text_with_tag_like_angle_brackets_is_not_treated_as_html(): void
    {
        $plain = 'до <b и c> после';

        $this->assertSame('до &lt;b и c&gt; после', PostFormatter::toTelegramHtml($plain));
        $this->assertSame($plain, PostFormatter::toPlain($plain));
        $this->assertSame('<p>до &lt;b и c&gt; после</p>', PostFormatter::toEditorHtml($plain));

        $this->assertSame('a &lt;test&gt; b', PostFormatter::toTelegramHtml('a <test> b'));
        $this->assertSame('a <test> b', PostFormatter::toPlain('a <test> b'));
    }
}
