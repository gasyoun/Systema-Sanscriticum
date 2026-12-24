<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Category;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class HindiDictionaryIndexContrastTest extends TestCase
{
    use RefreshDatabase;

    public function test_dictionary_badge_and_back_link_use_readable_brand_text(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['features.hindi_dictionary_drills' => true, 'features.cabinet_hybrid' => false]);
        $category = Category::factory()->create(['name' => 'Хинди', 'slug' => 'hindi']);
        $course = Course::factory()->create(['title' => 'Учебный хинди', 'slug' => 'hindi-test-dict']);
        $course->categories()->attach($category->id);
        $group = Group::create(['name' => 'Учебная группа']);
        $course->groups()->attach($group->id);
        Lesson::factory()->for($course)->create(['sort_order' => 1, 'block_number' => 1, 'is_published' => true, 'is_free' => false, 'is_preview' => false]);
        $user = User::factory()->create();
        $user->groups()->attach($group->id);
        Payment::withoutEvents(fn () => Payment::create(['user_id' => $user->id, 'course_id' => $course->id, 'amount' => 1000, 'tariff' => 'full', 'status' => 'paid']));

        foreach ([true, false] as $playlist) {
            config(['features.hindi_programme_playlist' => $playlist]);
            $response = $this->actingAs($user)->get(route('student.programme.hindi.vocab'))->assertOk();
            $page = new Crawler($response->getContent());
            $index = $page->filter('[data-testid="hindi-kostina-dict-index"]');
            $badge = $index->filterXPath('.//div[normalize-space(.)="Словарь"]');
            $this->assertSame(1, $badge->count());
            $this->assertContains('text-[#A94D1F]', explode(' ', $badge->attr('class')));
            $this->assertCount(12, $index->filter('[data-testid="hindi-kostina-dict-module"]'));
            $back = $index->filter('[data-testid="hindi-kostina-dict-back"]');
            $this->assertCount($playlist ? 1 : 0, $back);
            if ($playlist) {
                $this->assertContains('text-[#A94D1F]', explode(' ', $back->attr('class')));
                $this->assertSame(route('student.programme.hindi'), $back->attr('href'));
            }
        }
    }
}
