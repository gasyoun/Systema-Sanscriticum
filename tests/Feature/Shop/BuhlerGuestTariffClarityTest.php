<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\User;
use App\Support\BuhlerLessonPages;
use Tests\TestCase;

final class BuhlerGuestTariffClarityTest extends TestCase
{
    private function summary(string $slug, array $terms): string
    {
        $course = new Course(['slug' => $slug]);

        return view('shop.partials.trust-strip', ['course' => $course, 'longCourseTerms' => $terms])->render();
    }

    public function test_guest_reads_exact_current_terms_without_javascript(): void
    {
        $terms = [
            ['months' => 1, 'blocks_label' => 'Блок 10', 'base_price_formatted' => '4 321'],
            ['months' => 3, 'blocks_label' => 'Блоки 10–12', 'base_price_formatted' => '12 963'],
            ['months' => 12, 'blocks_label' => 'Блоки 10–21', 'base_price_formatted' => '51 852'],
        ];
        $html = $this->summary(BuhlerLessonPages::COURSE_SLUG, $terms);

        $this->assertStringContainsString('guest-buhler-purchase-summary', $html);
        $this->assertStringContainsString('1 мес. · Блок 10 · 4 321 ₽', $html);
        $this->assertStringContainsString('3 мес. · Блоки 10–12 · 12 963 ₽', $html);
        $this->assertStringContainsString('12 мес. · Блоки 10–21 · 51 852 ₽', $html);
        $this->assertStringContainsString('Опубликованные записи оплаченных блоков', $html);
        $this->assertStringContainsString('href="#tariffs"', $html);
        $this->assertStringNotContainsString('Записи всех занятий', $html);
        $this->assertStringNotContainsString('51 852', $this->summary(BuhlerLessonPages::COURSE_SLUG, [$terms[0]]));
    }

    public function test_no_new_summary_for_missing_terms_other_courses_or_signed_in_users(): void
    {
        $terms = [['months' => 1, 'blocks_label' => 'Блок 10', 'base_price_formatted' => '4 321']];

        $this->assertStringNotContainsString('guest-buhler-purchase-summary', $this->summary(BuhlerLessonPages::COURSE_SLUG, []));
        $this->assertStringNotContainsString('guest-buhler-purchase-summary', $this->summary('different-course', $terms));
        $this->actingAs(User::factory()->make());
        $this->assertStringNotContainsString('guest-buhler-purchase-summary', $this->summary(BuhlerLessonPages::COURSE_SLUG, $terms));
    }
}
