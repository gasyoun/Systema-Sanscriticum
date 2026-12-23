<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Support\BuhlerPages\Layout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class BuhlerClaimTableMobileWrappingTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_synthetic_lesson_keeps_long_claims_wrappable_after_sanitizing_the_lesson_body(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Redis::shouldReceive('set')->andReturn(false);
        $claim = 'saṃskṛtaśabdarūpaparicayaprakaraṇam';
        $course = Course::factory()->create(['title' => 'Учебный пример', 'slug' => 'fixture-sanskrit-claims']);
        $lesson = Lesson::factory()->for($course)->free()->create([
            'title' => 'Учебный урок',
            'content_html' => Layout::page('Учебный пример', 'Искусственное правило', 'Не данные реального курса.',
                [['Шаг фикстуры', 'fixture-1', 'Учебный материал']], [], [
                    ['TEST-123', 'OVERSTATED', $claim],
                    ['TEST-124', 'TRUE', 'Фраза для контроля'],
                ], null, []),
        ]);

        $page = $this->actingAs(User::factory()->create())
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk();
        $document = new Crawler($page->getContent());
        $table = $document->filterXPath('//table[thead/tr/th[normalize-space(.) = "Утверждение"]]');
        $this->assertCount(1, $table);
        $this->assertSame(['Клейм', 'Вердикт', 'Утверждение'], $table->filter('thead th')->each(
            fn (Crawler $header) => $header->text(),
        ));
        $rows = $table->filter('tbody tr');
        $this->assertCount(2, $rows);
        $first = $rows->first()->filter('td');
        $this->assertSame(['TEST-123', 'OVERSTATED', $claim], $first->each(fn (Crawler $cell) => $cell->text()));
        $this->assertSame('Фраза для контроля', $rows->last()->filter('td')->last()->text());
        $this->assertStringContainsString('overflow-wrap:anywhere;', $first->last()->attr('style') ?? '');
        $this->assertStringContainsString('overflow-wrap:anywhere;', $table->filter('thead th')->last()->attr('style') ?? '');
    }
}
