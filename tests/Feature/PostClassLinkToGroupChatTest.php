<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendZapisiBotMessageJob;
use App\Models\Course;
use App\Models\Group;
use App\Models\MarketingSetting;
use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PostClassLinkToGroupChatTest extends TestCase
{
    use RefreshDatabase;

    private function enable(int $lead = 30): void
    {
        config(['features.class_link_autopost' => true]);
        MarketingSetting::create([
            'class_link_autopost_enabled' => true,
            'class_link_autopost_lead_minutes' => $lead,
        ]);
    }

    public function test_group_link_preserves_query_parameters_through_html_rendering(): void
    {
        Queue::fake();
        $this->enable();
        $url = 'https://zoom.us/j/61?lang=ru&name=A%26B';
        $group = Group::create(['name' => 'Практика', 'telegram_chat_id' => '-100']);
        Schedule::create([
            'title' => 'Чтение & перевод',
            'start' => now()->addMinutes(10),
            'group_id' => $group->id,
            'zoom_join_url' => $url,
        ]);

        $this->artisan('classes:post-group-link')->assertSuccessful();
        $text = Queue::pushed(SendZapisiBotMessageJob::class)->sole()->text;
        $this->assertStringContainsString('Чтение &amp; перевод', $text);
        $this->assertStringContainsString('href="https://zoom.us/j/61?lang=ru&amp;name=A%26B"', $text);
        $this->assertSame($url, (new Crawler($text))->filter('a')->attr('href'));
    }

    public function test_link_message_dates_a_midnight_class_in_moscow(): void
    {
        Queue::fake();
        $this->travelTo(today()->setDate(2032, 2, 29)->setTime(23, 55));
        $this->enable();
        $group = Group::create(['name' => 'Практика', 'telegram_chat_id' => '-100']);
        Schedule::create([
            'title' => '0',
            'start' => now()->addMinutes(10),
            'group_id' => $group->id,
            'zoom_join_url' => 'https://zoom.us/j/61',
        ]);

        $this->artisan('classes:post-group-link')->assertSuccessful();
        $text = Queue::pushed(SendZapisiBotMessageJob::class)->sole()->text;
        $this->assertStringContainsString('«0»</b> начнется завтра в <b>00:05</b> (МСК)', $text);
    }

    public function test_posts_link_to_group_chat_once_and_dedups(): void
    {
        Queue::fake();
        $this->enable();

        $group = Group::create(['name' => 'Группа 42', 'telegram_chat_id' => '-1001234567890']);
        $schedule = Schedule::create([
            'title' => 'Йога-сутры',
            'start' => now()->addMinutes(10),
            'group_id' => $group->id,
            'zoom_join_url' => 'https://us02web.zoom.us/j/8807/?pwd=abc',
        ]);

        $this->artisan('classes:post-group-link')->assertSuccessful();

        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
        Queue::assertPushed(SendZapisiBotMessageJob::class, fn (SendZapisiBotMessageJob $job): bool => $job->chatId === '-1001234567890'
            && str_contains($job->text, 'us02web.zoom.us/j/8807')
            && str_contains($job->text, 'Йога-сутры'));

        $this->assertNotNull($schedule->fresh()->group_link_posted_at);

        // Повторный прогон не постит второй раз (дедуп).
        $this->artisan('classes:post-group-link')->assertSuccessful();
        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
    }

    public function test_falls_back_to_course_zoom_link(): void
    {
        Queue::fake();
        $this->enable();

        $course = Course::create(['title' => 'Аюрведа', 'slug' => 'ayurveda-test', 'zoom_link' => 'https://us02web.zoom.us/j/999']);
        $group = Group::create(['name' => 'Аюрведа-1', 'telegram_chat_id' => '-100999']);
        Schedule::create([
            'title' => 'Занятие 1',
            'start' => now()->addMinutes(10),
            'group_id' => $group->id,
            'course_id' => $course->id,
        ]);

        $this->artisan('classes:post-group-link')->assertSuccessful();
        Queue::assertPushed(SendZapisiBotMessageJob::class, fn (SendZapisiBotMessageJob $job): bool => str_contains($job->text, 'us02web.zoom.us/j/999'));
    }

    public function test_skips_when_disabled(): void
    {
        Queue::fake();
        config(['features.class_link_autopost' => true]);
        MarketingSetting::create(['class_link_autopost_enabled' => false]);

        $group = Group::create(['name' => 'G', 'telegram_chat_id' => '-100']);
        Schedule::create([
            'title' => 'X', 'start' => now()->addMinutes(10),
            'group_id' => $group->id, 'zoom_join_url' => 'https://zoom.us/j/1',
        ]);

        $this->artisan('classes:post-group-link')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    public function test_skips_when_env_killswitch_off(): void
    {
        Queue::fake();
        config(['features.class_link_autopost' => false]);
        MarketingSetting::create(['class_link_autopost_enabled' => true]);

        $group = Group::create(['name' => 'G', 'telegram_chat_id' => '-100']);
        Schedule::create([
            'title' => 'X', 'start' => now()->addMinutes(10),
            'group_id' => $group->id, 'zoom_join_url' => 'https://zoom.us/j/1',
        ]);

        $this->artisan('classes:post-group-link')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    /**
     * Дубль-гвардия (диагноз 26-08-2026): zapisi:remind-classes уже отправил
     * «Скоро занятие» в этот же чат (T-60 против наших T-15) — второй пост
     * от другого бота студенты читают как повтор. Не шлём и не помечаем.
     */
    public function test_skips_schedule_already_reminded_by_zapisi_bot(): void
    {
        Queue::fake();
        $this->enable();

        $group = Group::create(['name' => 'Группа 7', 'telegram_chat_id' => '-100777']);
        $schedule = Schedule::create([
            'title' => 'Занятие 7',
            'start' => now()->addMinutes(10),
            'group_id' => $group->id,
            'zoom_join_url' => 'https://zoom.us/j/7',
            'zapisi_reminded_at' => now()->subMinutes(45),
        ]);

        $this->artisan('classes:post-group-link')->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertNull($schedule->fresh()->group_link_posted_at);
    }

    public function test_skips_group_without_chat_id_and_leaves_unmarked(): void
    {
        Queue::fake();
        $this->enable();

        $group = Group::create(['name' => 'Без чата']); // нет telegram_chat_id
        $schedule = Schedule::create([
            'title' => 'X', 'start' => now()->addMinutes(10),
            'group_id' => $group->id, 'zoom_join_url' => 'https://zoom.us/j/1',
        ]);

        $this->artisan('classes:post-group-link')->assertSuccessful();
        Queue::assertNothingPushed();
        // Не помечаем отправленным — чтобы после заполнения чата ссылка ушла.
        $this->assertNull($schedule->fresh()->group_link_posted_at);
    }

    public function test_skips_schedule_outside_lead_window(): void
    {
        Queue::fake();
        $this->enable(15);

        $group = Group::create(['name' => 'G', 'telegram_chat_id' => '-100']);
        Schedule::create([
            'title' => 'Позже', 'start' => now()->addHours(3),
            'group_id' => $group->id, 'zoom_join_url' => 'https://zoom.us/j/1',
        ]);

        $this->artisan('classes:post-group-link')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    /**
     * Инцидент 11-09-2026 (курс 348): слот с двумя живыми строками не должен
     * дать два поста — один autopost на слот, помечаются все строки слота.
     */
    public function test_two_rows_in_one_slot_post_once_and_both_marked(): void
    {
        Queue::fake();
        $this->enable();

        $group = Group::create(['name' => 'Гр. 86', 'telegram_chat_id' => '-1001907383186']);
        $start = now()->addMinutes(10);

        $a = Schedule::create([
            'title' => 'Серия (#76, слот)', 'start' => $start,
            'group_id' => $group->id, 'zoom_join_url' => 'https://zoom.us/j/slot',
        ]);
        $b = Schedule::create([
            'title' => 'Серия (#77, слот)', 'start' => $start,
            'group_id' => $group->id, 'zoom_join_url' => 'https://zoom.us/j/slot',
        ]);

        $this->artisan('classes:post-group-link')->assertSuccessful();

        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
        $this->assertNotNull($a->fresh()->group_link_posted_at);
        $this->assertNotNull($b->fresh()->group_link_posted_at);
    }

    /** Зеркальная гвардия по слоту: zapisi напомнил ЛЮБУЮ строку слота — слот покрыт. */
    public function test_skips_slot_when_any_row_already_reminded_by_zapisi(): void
    {
        Queue::fake();
        $this->enable();

        $group = Group::create(['name' => 'Гр. 87', 'telegram_chat_id' => '-1001907383187']);
        $start = now()->addMinutes(10);

        Schedule::create([
            'title' => 'A', 'start' => $start,
            'group_id' => $group->id, 'zoom_join_url' => 'https://zoom.us/j/a',
            'zapisi_reminded_at' => now()->subMinutes(5),
        ]);
        $b = Schedule::create([
            'title' => 'B', 'start' => $start,
            'group_id' => $group->id, 'zoom_join_url' => 'https://zoom.us/j/b',
        ]);

        $this->artisan('classes:post-group-link')->assertSuccessful();
        Queue::assertNothingPushed();
        $this->assertNull($b->fresh()->group_link_posted_at);
    }

    /**
     * Инцидент 04-11-2026 (гр.62): протухшая метка @zapisi_ORSbot от прежней даты
     * строки не должна выключать автопостинг ссылки через дубль-гвардию.
     */
    public function test_stale_zapisi_mark_from_previous_date_does_not_block_post(): void
    {
        Queue::fake();
        $this->enable();

        $group = Group::create(['name' => 'гр.62', 'telegram_chat_id' => '-100062']);
        $schedule = Schedule::create([
            'title' => 'Грамматика гр.62',
            'start' => now()->addMinutes(10),
            'group_id' => $group->id,
            'zoom_join_url' => 'https://zoom.us/j/62',
            'zapisi_reminded_at' => now()->subDays(14),
        ]);

        $this->artisan('classes:post-group-link')->assertSuccessful();

        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
        $this->assertNotNull($schedule->fresh()->group_link_posted_at);
    }

    public function test_stale_own_mark_from_previous_date_does_not_suppress_post(): void
    {
        Queue::fake();
        $this->enable();

        $group = Group::create(['name' => 'гр.62', 'telegram_chat_id' => '-100062']);
        Schedule::create([
            'title' => 'Грамматика гр.62',
            'start' => now()->addMinutes(10),
            'group_id' => $group->id,
            'zoom_join_url' => 'https://zoom.us/j/62',
            'group_link_posted_at' => now()->subDays(14),
        ]);

        $this->artisan('classes:post-group-link')->assertSuccessful();

        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
    }
}
