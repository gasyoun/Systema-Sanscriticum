<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\SeoTitle;
use PHPUnit\Framework\TestCase;

/**
 * H-title: 60-character title budget, brand fallback and suffix stripping.
 */
class SeoTitleTest extends TestCase
{
    public function test_short_base_gets_short_brand(): void
    {
        $title = SeoTitle::render('Курсы санскрита с нуля');

        $this->assertSame('Курсы санскрита с нуля | ОРС', $title);
        $this->assertStringNotContainsString('Общество ревнителей', $title);
    }

    public function test_medium_base_falls_back_to_short_brand(): void
    {
        $title = SeoTitle::render('Грамматика санскрита онлайн с М. Ю. Гасунсом');

        $this->assertStringEndsWith('| ОРС', $title);
        $this->assertLessThanOrEqual(SeoTitle::MAX_LENGTH, mb_strlen($title));
    }

    public function test_long_base_is_truncated_within_budget(): void
    {
        $title = SeoTitle::render(str_repeat('очень длинный заголовок ', 5));

        $this->assertLessThanOrEqual(SeoTitle::MAX_LENGTH, mb_strlen($title));
        $this->assertStringContainsString('…', $title);
        $this->assertStringEndsWith('| ОРС', $title);
    }

    public function test_truncation_preserves_unicode_characters_at_the_cut_boundary(): void
    {
        foreach (['ओ', 'औ', 'р'] as $letter) {
            $input = str_repeat($letter, 61);
            $plain = SeoTitle::plain($input);
            $this->assertTrue(mb_check_encoding($plain, 'UTF-8'));
            $this->assertSame(str_repeat($letter, 59).'…', $plain);
            $this->assertSame(60, mb_strlen($plain));

            $branded = SeoTitle::render($input);
            $this->assertTrue(mb_check_encoding($branded, 'UTF-8'));
            $this->assertSame(str_repeat($letter, 53).'… | ОРС', $branded);
            $this->assertSame(60, mb_strlen($branded));
        }
    }

    public function test_branded_truncation_keeps_a_whole_word_that_fits(): void
    {
        $prefix = 'Индийская литература: древние сюжеты и история';

        foreach (['театра', 'танцев'] as $subject) {
            $base = $prefix.' '.$subject;
            $this->assertSame($base.'… | ОРС', SeoTitle::render($base.' для начинающих'));
        }

        $this->assertSame(
            $prefix.'… | ОРС',
            SeoTitle::render($prefix.' театральных постановок')
        );
    }

    public function test_plain_truncation_keeps_a_whole_word_that_fits(): void
    {
        $base = 'История индийской культуры: мифы, ритуалы и старые сказания';

        $this->assertSame($base.'…', SeoTitle::plain($base.' для начинающих'));
    }

    public function test_truncation_still_removes_only_trailing_punctuation(): void
    {
        foreach (['—', '–', '.', '-'] as $punctuation) {
            $this->assertSame(str_repeat('x', 58).'…', SeoTitle::plain(str_repeat('x', 58).$punctuation.'extra'));
            $this->assertSame(str_repeat('x', 52).'… | ОРС', SeoTitle::render(str_repeat('x', 52).$punctuation.'extra'));
        }
    }

    public function test_existing_brand_is_stripped_before_reappending(): void
    {
        $this->assertSame(
            'Статьи о санскрите | ОРС',
            SeoTitle::render('Статьи о санскрите — Общество ревнителей санскрита — ОРС')
        );
    }

    public function test_plain_does_not_add_brand(): void
    {
        $title = SeoTitle::plain('Бесплатное вводное занятие: Традиции толкования упанишад');

        $this->assertStringNotContainsString('| ОРС', $title);
        $this->assertLessThanOrEqual(SeoTitle::MAX_LENGTH, mb_strlen($title));
    }

    public function test_empty_base_returns_org_name(): void
    {
        $this->assertSame('Общество ревнителей санскрита', SeoTitle::render(null));
    }
}
