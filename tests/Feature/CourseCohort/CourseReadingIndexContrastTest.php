<?php

declare(strict_types=1);

namespace Tests\Feature\CourseCohort;

use App\Models\Course;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class CourseReadingIndexContrastTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_reading_indexes_use_readable_metadata_on_dark_cards(): void
    {
        Queue::fake();
        Mail::fake();
        foreach (['nalopakhyana' => 3, 'subhashita' => 1] as $key => $count) {
            $slug = 'fixture-'.$key;
            config(["cohort_courses.$key.enabled" => true, "cohort_courses.$key.course_slug" => $slug]);
            $course = Course::factory()->create(['slug' => $slug]);
            $user = User::factory()->create();
            Payment::withoutEvents(fn () => Payment::create([
                'user_id' => $user->id, 'course_id' => $course->id, 'amount' => 9990,
                'tariff' => 'full', 'status' => 'paid',
            ]));
            $response = $this->actingAs($user->fresh())->get('/dvaram/reading/kurs/'.$key)->assertOk();
            $links = (new Crawler($response->getContent()))->filter('a[href*="/reading/kurs/'.$key.'/"]');
            $this->assertCount($count, $links);
            $this->assertCount($count, $links->filter('span.text-gray-400.text-xs.shrink-0'));
            $this->assertCount($count > 1 ? $count : 0, $links->filter('span.text-gray-400.mr-2'));
        }
    }
}
