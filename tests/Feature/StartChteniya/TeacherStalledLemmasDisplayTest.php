<?php

declare(strict_types=1);

namespace Tests\Feature\StartChteniya;

use App\Filament\Pages\StartChteniyaStalledLemmas;
use App\Models\ActivityEvent;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class TeacherStalledLemmasDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_report_names_the_lemma_and_preserves_a_sample_form(): void
    {
        Http::fake(fn () => Http::response([], 503));
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $teacher = Teacher::create(['name' => 'Преподаватель фикстуры', 'email' => 'stalled-report-teacher@example.test']);
        $user = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]);
        $student = User::factory()->create();
        $url = StartChteniyaStalledLemmas::getUrl(panel: 'admin');

        $this->actingAs($user);
        $this->get($url)->assertOk()->assertSeeText('Пока нет данных');

        // Two inflected forms of the same key occur in the tracked Hitopadeśa pack.
        foreach (['satām', 'astu'] as $form) {
            DB::table('activity_events')->insert([
                'user_id' => $student->id,
                'event_type' => ActivityEvent::TYPE_READING_TOKEN_LOOKUP,
                'event_data' => json_encode(
                    ['pack' => 'hitopadesa-0', 'lemma_slp1' => 'as', 'surface' => $form],
                    JSON_THROW_ON_ERROR,
                ),
            ]);
        }
        DB::table('activity_events')->insert([
            'user_id' => $student->id,
            'event_type' => ActivityEvent::TYPE_READING_TOKEN_LOOKUP,
            'event_data' => json_encode(
                ['pack' => 'hitopadesa-0', 'lemma_slp1' => 'sidDi', 'surface' => 'siddhiḥ'],
                JSON_THROW_ON_ERROR,
            ),
        ]);

        DB::enableQueryLog();
        $response = $this->get($url)->assertOk()->assertDontSeeText('Пока нет данных');
        $writes = array_filter(
            DB::getQueryLog(),
            fn (array $entry) => preg_match('/^\s*(insert|update|delete|replace)\b/i', $entry['query']),
        );
        DB::disableQueryLog();
        $this->assertSame([], $writes);
        Http::assertNothingSent();

        $table = (new Crawler($response->getContent()))
            ->filterXPath('//main//table[thead//th[normalize-space(.)="Пакет"]]');
        $this->assertCount(1, $table);
        $rows = $table->filter('tbody tr');
        $this->assertCount(2, $rows);
        $this->assertSame(['hitopadesa-0', '2', '1', '0'], array_slice(
            $rows->eq(0)->filter('td')->each(fn (Crawler $cell): string => $cell->text()),
            1,
        ));
        $this->assertSame(['hitopadesa-0', '1', '1', '0'], array_slice(
            $rows->eq(1)->filter('td')->each(fn (Crawler $cell): string => $cell->text()),
            1,
        ));
        $this->assertSame('as В тексте: satām', $rows->eq(0)->filter('td')->first()->text());
        $this->assertSame('sidDi В тексте: siddhiḥ', $rows->eq(1)->filter('td')->first()->text());
        $this->assertSame('Ключ леммы', $table->filter('thead th')->first()->text());
        $this->assertSame('sidDi', $rows->eq(1)->filter('td code')->text());
        $this->assertNull($rows->eq(1)->filter('td code')->attr('lang'));
        $this->assertSame('siddhiḥ', $rows->eq(1)->filter('td span[lang="sa-Latn"]')->text());
    }
}
