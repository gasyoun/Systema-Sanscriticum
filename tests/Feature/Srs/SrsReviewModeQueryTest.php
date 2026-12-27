<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Livewire\SrsReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SrsReviewModeQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_string_mode_falls_back_to_classic(): void
    {
        config(['srs.enabled' => true]);

        Livewire::actingAs(User::factory()->create())
            ->withQueryParams(['mode' => ['mc']])
            ->test(SrsReview::class)
            ->assertStatus(200)
            ->assertSet('mode', 'classic');
    }
}
