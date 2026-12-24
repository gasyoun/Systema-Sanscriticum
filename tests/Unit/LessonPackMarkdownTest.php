<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\LessonPackMarkdown;
use PHPUnit\Framework\TestCase;

final class LessonPackMarkdownTest extends TestCase
{
    public function test_lf_crlf_and_lone_cr_produce_the_same_markdown_structure(): void
    {
        $lines = [
            '# Синтетика',
            '',
            '- **один**',
            '- *два*',
            '',
            '> Цитата',
            '---',
            '1. धर्मः',
            '2. guṇa',
            '',
            '<script>example</script>',
        ];
        $expected = implode("\n", [
            '<h2>Синтетика</h2>',
            '<ul>',
            '<li><strong>один</strong></li>',
            '<li><em>два</em></li>',
            '</ul>',
            '<blockquote>Цитата</blockquote>',
            '<hr>',
            '<ol>',
            '<li>धर्मः</li>',
            '<li>guṇa</li>',
            '</ol>',
            '<p>&lt;script&gt;example&lt;/script&gt;</p>',
        ]);

        foreach (["\n", "\r\n", "\r"] as $separator) {
            $this->assertSame($expected, LessonPackMarkdown::toHtml(implode($separator, $lines)));
        }
    }

    public function test_adjacent_markdown_list_types_are_sibling_lists(): void
    {
        $markdown = "- Разбор слова\n1. Шаг разбора\n- Пример";
        $expected = "<ul>\n<li>Разбор слова</li>\n</ul>\n"
            ."<ol>\n<li>Шаг разбора</li>\n</ol>\n"
            ."<ul>\n<li>Пример</li>\n</ul>";

        $this->assertSame($expected, LessonPackMarkdown::toHtml($markdown));
    }

    public function test_mixed_line_endings_do_not_merge_adjacent_blocks(): void
    {
        $this->assertSame(
            "<h2>Заголовок</h2>\n<ul>\n<li>один</li>\n<li>два</li>\n</ul>\n<p>Текст</p>",
            LessonPackMarkdown::toHtml("# Заголовок\r- один\n- два\r\n\rТекст"),
        );
    }
}
