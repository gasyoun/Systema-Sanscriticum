<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class LeaderboardStudentCopyTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_dashboard_does_not_show_administrator_import_instructions(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['features.cabinet_hybrid' => false, 'prana.enabled' => true]);
        $this->actingAs(User::factory()->create())->get(route('student.dashboard'))->assertOk()
            ->assertSeeText('Таблицы лидеров')
            ->assertSeeText('Рейтинг появится после загрузки результатов Memrise.')
            ->assertSeeText('Повторяйте карточки в SRS')
            ->assertSeeText('Залогиньтесь и пройдите раунд на /lila')
            ->assertDontSee('leaderboard:import-memrise', false)
            ->assertDontSee('memrise_username', false)
            ->assertDontSee('config/leaderboards.php', false);
    }

    public function test_default_leaderboard_remains_visible_without_alpine(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['features.cabinet_hybrid' => false, 'prana.enabled' => true]);

        $html = $this->actingAs(User::factory()->create())
            ->get(route('student.dashboard'))->assertOk()->getContent();
        $page = new Crawler($html);
        $root = $page->filterXPath('//*[@x-data and contains(@x-data, "board:") and contains(@x-data, "period:")]');
        $this->assertCount(1, $root);

        $boards = $root->filterXPath('.//div[starts-with(@x-show, "board ===")]');
        $this->assertGreaterThan(0, $boards->count());
        foreach ($boards as $i => $board) {
            $this->assertFalse($board->hasAttribute('x-cloak'), 'Board must not depend on Alpine removing cloak.');
            $this->assertSame($i !== 0, str_contains($board->getAttribute('style'), 'display: none'));
            $periods = (new Crawler($board))->filterXPath('.//div[starts-with(@x-show, "period ===")]');
            $this->assertCount(3, $periods);
            foreach ($periods as $j => $period) {
                $this->assertFalse($period->hasAttribute('x-cloak'), 'Period must not depend on Alpine removing cloak.');
                $this->assertSame($j !== 0, str_contains($period->getAttribute('style'), 'display: none'));
            }
        }
        $this->assertStringContainsString('Пока пусто за эту неделю.', $boards->eq(0)->text());
    }
}
