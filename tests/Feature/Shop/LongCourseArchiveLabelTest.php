<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Tariff;
use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class LongCourseArchiveLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_finished_single_block_is_labelled_as_recordings_without_changing_the_offers(): void
    {
        [$course, $block, $quarter, $year] = $this->makeOffers('finished', now()->subWeek());

        $response = $this->get(route('shop.course.show', $course->slug))
            ->assertOk()
            ->assertSee('УЖЕ ПРОШЕЛ — В ЗАПИСИ');

        $selector = (new Crawler($response->getContent()))->filter('[data-testid="long-course-term-selector"]');
        $action = $selector->filter('a[x-text="options[selected].cta"]');

        $this->assertSame('Купить записи блока 1', $action->text());
        $this->assertSame(route('checkout.show', $block), $action->attr('href'));
        $this->assertStringContainsString('Записи блока 1', $selector->filter('button')->first()->text());
        $this->assertStringContainsString('4 800 ₽', $selector->text());
        $this->assertStringContainsString('14 400 ₽', $selector->text());
        $this->assertStringContainsString('57 600 ₽', $selector->text());
        $this->assertSame(
            [route('checkout.show', $block), route('checkout.show', $quarter), route('checkout.show', $year)],
            $selector->filter('.sr-only a')->each(fn (Crawler $link): string => $link->attr('href')),
        );
    }

    public function test_current_or_undated_block_keeps_the_original_one_month_label(): void
    {
        foreach ([['current', now()->subDay(), true], ['undated', null, false]] as [$case, $endsAt, $isCurrent]) {
            [$course, $block] = $this->makeOffers($case, $endsAt, $isCurrent);

            $response = $this->get(route('shop.course.show', $course->slug))->assertOk();
            $selector = (new Crawler($response->getContent()))->filter('[data-testid="long-course-term-selector"]');
            $action = $selector->filter('a[x-text="options[selected].cta"]');

            $this->assertSame('Оплатить 1 месяц', $action->text());
            $this->assertSame(route('checkout.show', $block), $action->attr('href'));
        }
    }

    /**
     * @return array{Course, Tariff, Tariff, Tariff}
     */
    private function makeOffers(string $case, ?DateTimeInterface $endsAt, bool $isCurrent = false): array
    {
        config(['features.long_course_term_tariffs' => true]);

        $course = Course::factory()->live()->create([
            'slug' => 'grammatika-po-kocerginoi-term-label-'.$case,
            'is_completed' => false,
        ]);
        $courseBlock = CourseBlock::create([
            'course_id' => $course->id,
            'number' => 1,
            'title' => 'Блок 1',
            'ends_at' => $endsAt,
            'is_current' => $isCurrent,
            'is_active' => true,
        ]);
        $block = Tariff::factory()->block(1)->for($course)->create(['course_block_id' => $courseBlock->id]);
        $quarter = Tariff::factory()->for($course)->create([
            'title' => 'Квартал',
            'type' => 'bundle',
            'start_block' => 1,
            'end_block' => 3,
            'price' => 14400,
        ]);
        $year = Tariff::factory()->for($course)->create([
            'title' => 'Год',
            'type' => 'bundle',
            'start_block' => 1,
            'end_block' => 12,
            'price' => 57600,
        ]);

        return [$course, $block, $quarter, $year];
    }
}
