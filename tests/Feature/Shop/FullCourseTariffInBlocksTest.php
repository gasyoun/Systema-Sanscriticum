<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Tariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Переключатель «Весь курс / По блокам» стоит в одной строке с заголовком,
 * а тариф «весь курс» продублирован в сетке блоков — выгодный вариант не
 * теряется, когда покупатель смотрит блоки.
 */
class FullCourseTariffInBlocksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-13 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function courseWithFourBlocks(): Course
    {
        $course = Course::factory()->create([
            'slug' => 'four-blocks',
            'format' => 'live',
            'is_visible' => true,
            'lessons_count' => 16,
        ]);

        Tariff::factory()->for($course)->create([
            'title' => 'Полный курс',
            'type' => 'full',
            'price' => 19200,
        ]);

        foreach ([1, 2, 3, 4] as $number) {
            $block = CourseBlock::create([
                'course_id' => $course->id,
                'number' => $number,
                'title' => 'Блок '.$number,
                'starts_at' => Carbon::parse('2027-01-11')->addWeeks($number - 1),
                'ends_at' => Carbon::parse('2027-01-31')->addWeeks($number - 1),
                'is_active' => true,
            ]);

            Tariff::factory()->for($course)->create([
                'title' => 'Блок '.$number,
                'type' => 'block',
                'block_number' => $number,
                'course_block_id' => $block->id,
                'price' => 4800,
            ]);
        }

        return $course;
    }

    /** @test */
    public function the_tariff_toggle_shares_a_row_with_the_heading(): void
    {
        $course = $this->courseWithFourBlocks();

        $html = $this->get('/k/'.$course->slug)->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="tariffs-heading-row"', $html);
        $this->assertMatchesRegularExpression(
            '/data-testid="tariffs-heading-row".{0,1200}?data-testid="tariff-tabs"/s',
            $html,
            'Переключатель тарифов должен находиться внутри строки заголовка.'
        );
    }

    /** @test */
    public function the_full_course_tariff_is_duplicated_in_the_blocks_grid(): void
    {
        $course = $this->courseWithFourBlocks();

        $html = $this->get('/k/'.$course->slug)->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="tariff-full-in-blocks"', $html);
        // Тариф «весь курс» показан дважды: во вкладке и в сетке блоков.
        $this->assertSame(2, substr_count($html, 'data-testid="full-tariff-card"'));
        // Четыре блока в трёхколоночной сетке оставляют две свободные ячейки —
        // дубль занимает их, а не оставляет дыру.
        $this->assertMatchesRegularExpression(
            '/data-testid="tariff-full-in-blocks" class="md:col-span-2 xl:col-span-2"|class="md:col-span-2 xl:col-span-2" data-testid="tariff-full-in-blocks"/',
            $html
        );
    }

    /** @test */
    public function a_course_without_blocks_has_no_duplicate_full_tariff_card(): void
    {
        $course = Course::factory()->create([
            'slug' => 'full-only',
            'format' => 'live',
            'is_visible' => true,
        ]);
        Tariff::factory()->for($course)->create([
            'title' => 'Полный курс',
            'type' => 'full',
            'price' => 19200,
        ]);

        $html = $this->get('/k/'.$course->slug)->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="tariff-full-in-blocks"', $html);
        $this->assertSame(1, substr_count($html, 'data-testid="full-tariff-card"'));
    }
}
