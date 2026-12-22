<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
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
}
