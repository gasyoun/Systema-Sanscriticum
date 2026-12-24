<?php

declare(strict_types=1);

namespace Tests\Feature\StartChteniya;

use App\Models\Course;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class ReadingPackBackLinkContrastTest extends TestCase
{
    use RefreshDatabase;

    public function test_entitled_reader_has_a_visible_return_link(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $course = Course::factory()->create(['slug' => 'start-chteniya']);
        config([
            'features.kosha_reader' => true,
            'features.start_chteniya_cohort' => true,
            'start_chteniya.course_slug' => $course->slug,
        ]);
        $user = User::factory()->create();
        Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 9990,
            'tariff' => 'full',
            'status' => 'paid',
        ]));

        $response = $this->actingAs($user->fresh())->get('/dvaram/reading/hitopadesa-0')
            ->assertOk()->assertSee('Hitopadeśa — Prastāvikā (opening)');
        $page = new Crawler($response->getContent());
        $link = $page->selectLink('← Все тексты курса');
        $this->assertCount(1, $link);
        $this->assertSame(route('student.reading.index'), $link->attr('href'));
        $this->assertStringContainsString('text-gray-900', $link->attr('class'));
        $this->assertStringContainsString('focus-visible:ring-2', $link->attr('class'));
        $this->assertStringNotContainsString('text-gray-400', $link->attr('class'));
    }
}
