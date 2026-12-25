<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\Course;
use App\Models\CourseFavorite;
use App\Models\CourseWaitlistItem;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class HybridCourseFavoritesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        config(['features.course_favorites' => true]);
    }

    private function course(string $slug): Course
    {
        return Course::create([
            'title' => 'Synthetic course '.$slug,
            'slug' => $slug,
            'is_visible' => true,
        ]);
    }

    private function dashboard(bool $hybrid): Crawler
    {
        config(['features.cabinet_hybrid' => $hybrid]);

        return new Crawler($this->get(route('student.dashboard'))->assertOk()
            ->assertViewIs($hybrid ? 'student.hybrid.home' : 'student.dashboard')->getContent());
    }

    public function test_my_saved_favorites_are_visible_in_both_dashboards_and_survive_reopening(): void
    {
        $course = $this->course('my-study-course');
        $other = $this->course('other-study-course');
        $waitlist = CourseWaitlistItem::create([
            'slug' => 'my-study-waitlist',
            'course_title' => 'Synthetic waitlist',
            'teacher_name' => 'Fixture teacher',
            'min_payers' => 8,
            'kind' => 'other',
        ]);
        $user = User::factory()->create();
        CourseFavorite::create(['user_id' => User::factory()->create()->id, 'course_id' => $other->id]);
        $this->actingAs($user);
        $this->postJson('/favorites/toggle', ['course_id' => $course->id])
            ->assertOk()->assertJson(['favorited' => true]);
        $this->postJson('/favorites/toggle', ['waitlist_slug' => $waitlist->slug])
            ->assertOk()->assertJson(['favorited' => true]);

        $stored = fn () => CourseFavorite::query()->where('user_id', $user->id)->orderBy('id')->get()
            ->map(fn (CourseFavorite $row) => $row->getAttributes())->all();
        $before = $stored();
        $this->assertCount(2, $before);

        foreach ([false, true] as $hybrid) {
            $page = $this->dashboard($hybrid);
            $rows = $page->filter('#favorites-card [data-favorite-row]');
            $this->assertCount(2, $rows);
            $courseRow = $rows->filter('[data-favorite-row="c:'.$course->id.'"]');
            $this->assertSame(route('shop.course.show', $course->slug), $courseRow->filter('a')->attr('href'));
            $this->assertSame('true', $courseRow->filter('button[data-favorite]')->attr('aria-pressed'));
            $waitlistRow = $rows->filter('[data-favorite-row="w:'.$waitlist->slug.'"]');
            $this->assertStringContainsString($waitlist->course_title, $waitlistRow->text());
            $this->assertSame('true', $waitlistRow->filter('button[data-favorite]')->attr('aria-pressed'));
            $this->assertCount(0, $rows->filter('[data-favorite-row="c:'.$other->id.'"]'));
            $this->assertSame($before, $stored());
        }

        $this->postJson('/favorites/toggle', ['course_id' => $course->id])
            ->assertOk()->assertJson(['favorited' => false]);
        $rows = $this->dashboard(true)->filter('#favorites-card [data-favorite-row]');
        $this->assertCount(1, $rows);
        $this->assertSame('w:'.$waitlist->slug, $rows->first()->attr('data-favorite-row'));

        config(['features.course_favorites' => false]);
        $this->assertCount(0, $this->dashboard(true)->filter('#favorites-card'));
        $this->assertCount(1, $stored());

        config(['features.course_favorites' => true]);
        $this->assertCount(1, $this->dashboard(true)->filter('#favorites-card [data-favorite-row]'));
        $this->postJson('/favorites/toggle', ['waitlist_slug' => $waitlist->slug])
            ->assertOk()->assertJson(['favorited' => false]);
        $this->assertCount(0, $this->dashboard(true)->filter('#favorites-card'));
        $this->assertCount(0, $stored());
    }

    public function test_recovery_mode_keeps_the_existing_no_offer_layout_without_deleting_favorites(): void
    {
        $course = $this->course('recovery-study-course');
        $user = User::factory()->create();
        $favorite = CourseFavorite::create(['user_id' => $user->id, 'course_id' => $course->id]);

        Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 4800,
            'tariff' => 'block_2',
            'status' => 'failed',
            'is_conditional' => false,
        ]));

        $this->actingAs($user);
        $page = $this->dashboard(true);
        $this->assertCount(1, $page->filter('[data-cabinet-mode="recovery"]'));
        $this->assertCount(0, $page->filter('#favorites-card'));
        $this->assertDatabaseHas('course_favorites', ['id' => $favorite->id]);
    }
}
