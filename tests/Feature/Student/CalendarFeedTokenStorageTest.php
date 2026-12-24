<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CalendarFeedTokenStorageTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function issued_feed_token_is_encrypted_and_still_opens_the_feed(): void
    {
        $user = User::factory()->create();
        $token = $user->calendarFeedToken()->token;
        $stored = (string) DB::table('feed_tokens')->where('user_id', $user->id)->value('token');
        $hash = (string) DB::table('feed_tokens')->where('user_id', $user->id)->value('token_hash');

        $this->assertNotSame($token, $stored);
        $this->assertSame($token, Crypt::decryptString($stored));
        $this->assertSame(hash('sha256', $token), $hash);

        $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => $token]))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/calendar; charset=utf-8');

        $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => str_repeat('x', 48)]))
            ->assertNotFound();
    }

    #[Test]
    public function migration_encrypts_a_legacy_plaintext_feed_token_without_breaking_the_url(): void
    {
        $user = User::factory()->create();
        $plain = str_repeat('b', 48);

        DB::table('feed_tokens')->insert([
            'user_id' => $user->id,
            'token' => $plain,
            'token_hash' => null,
            'revoked_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_12_24_130000_encrypt_feed_tokens.php');
        $migration->up();

        $stored = (string) DB::table('feed_tokens')->where('user_id', $user->id)->value('token');

        $this->assertNotSame($plain, $stored);
        $this->assertSame($plain, Crypt::decryptString($stored));
        $this->assertSame(hash('sha256', $plain), DB::table('feed_tokens')->where('user_id', $user->id)->value('token_hash'));

        $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => $plain]))
            ->assertOk();
    }

    #[Test]
    public function cabinet_calendar_still_shows_the_feed_url(): void
    {
        $user = User::factory()->create();
        $token = $user->calendarFeedToken()->token;

        $this->actingAs($user)
            ->get(route('student.calendar'))
            ->assertOk()
            ->assertSee($token, false);
    }
}
