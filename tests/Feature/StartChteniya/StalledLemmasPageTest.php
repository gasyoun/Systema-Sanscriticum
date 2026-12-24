<?php

declare(strict_types=1);

namespace Tests\Feature\StartChteniya;

use App\Filament\Pages\StartChteniyaStalledLemmas;
use App\Models\ActivityEvent;
use App\Models\Course;
use App\Models\Payment;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/** H2107 — teacher-facing stalled-lemma page, same idiom as TeacherAnalyticsTest. */
class StalledLemmasPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
    }

    private function entitledUser(): User
    {
        $course = Course::factory()->create(['slug' => 'start-chteniya']);
        config(['start_chteniya.course_slug' => $course->slug]);
        config([
            'features.kosha_reader' => true,
            'features.start_chteniya_cohort' => true,
        ]);
        $user = User::factory()->create();

        Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 9990,
            'tariff' => 'full',
            'status' => 'paid',
        ]);

        return $user->fresh();
    }

    #[Test]
    public function admin_sees_the_page_with_stalled_lemma_data(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'role' => Roles::ADMIN]);
        $student = $this->entitledUser();

        $this->actingAs($student)->post('/dvaram/reading/hitopadesa-0/lookup', ['sentence' => 0, 'token' => 0]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $this->assertTrue(StartChteniyaStalledLemmas::canAccess());

        Livewire::test(StartChteniyaStalledLemmas::class)
            ->assertOk()
            ->assertSee('Топ застрявших лемм');
    }

    public function test_report_has_a_named_scroll_region_and_scoped_table_headers(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->create(['is_admin' => true, 'role' => Roles::ADMIN]);
        $student = User::factory()->create();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);
        $url = StartChteniyaStalledLemmas::getUrl(panel: 'admin');
        $empty = $this->get($url)->assertOk();
        $this->assertCount(0, (new Crawler($empty->getContent()))->filter('[aria-label="Прокрутка таблицы застрявших лемм"]'));

        DB::table('activity_events')->insert([
            'user_id' => $student->id,
            'event_type' => ActivityEvent::TYPE_READING_TOKEN_LOOKUP,
            'event_data' => json_encode(['pack' => 'fixture-pack', 'lemma_slp1' => str_repeat('a', 80)], JSON_THROW_ON_ERROR),
        ]);
        $response = $this->get($url)->assertOk();
        $page = new Crawler($response->getContent());
        $region = $page->filter('[aria-label="Прокрутка таблицы застрявших лемм"]');
        $this->assertCount(1, $region);
        $this->assertSame('0', $region->attr('tabindex'));
        $this->assertSame('region', $region->attr('role'));
        $this->assertContains('overflow-x-auto', explode(' ', $region->attr('class')));
        $this->assertSame('Топ застрявших лемм', $region->filter('caption')->text());
        $this->assertCount(5, $region->filter('thead th[scope="col"]'));
        $this->assertSame(str_repeat('a', 80), $region->filter('tbody code')->text());
    }

    #[Test]
    public function a_plain_student_cannot_access_the_page(): void
    {
        $student = User::factory()->create();

        $this->actingAs($student);

        $this->assertFalse(StartChteniyaStalledLemmas::canAccess());
    }
}
