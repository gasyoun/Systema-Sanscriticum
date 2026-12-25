<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\PranaTransferController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PranaTransferRecipientGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_unknown_and_known_emails_share_the_sender_limit_error(): void
    {
        $sender = $this->student('gate-sender@example.test', 0);
        $recipient = $this->student('gate-known@example.test', 0, 'Секретное Имя Получателя');

        $missing = $this->actingAs($sender)->from(route('student.dashboard'))->post(route('student.prana.transfer'), [
            'email' => 'gate-missing@example.test',
            'amount' => 1,
        ]);
        $missingError = $missing->getSession()->get('prana_error');

        $known = $this->actingAs($sender)->from(route('student.dashboard'))->post(route('student.prana.transfer'), [
            'email' => $recipient->email,
            'amount' => 1,
        ]);

        $missing->assertRedirect();
        $known->assertRedirect();
        $this->assertSame('Недостаточно праны: запрошено 1, доступно 0.', $missingError);
        $this->assertSame($missingError, $known->getSession()->get('prana_error'));
        $this->assertSame(0, (int) DB::table('users')->where('id', $recipient->id)->value('prana_balance'));
    }

    public function test_funded_sender_does_not_learn_that_an_email_is_unregistered_or_see_the_recipient_name(): void
    {
        $sender = $this->student('gate-funded@example.test', 5);
        $recipient = $this->student('gate-friend@example.test', 0, 'Секретное Имя Получателя');

        $missing = $this->actingAs($sender)->from(route('student.dashboard'))->post(route('student.prana.transfer'), [
            'email' => 'gate-nobody@example.test',
            'amount' => 1,
        ]);
        $missingError = $missing->getSession()->get('prana_error');
        $missingPage = $this->actingAs($sender)->get(route('student.dashboard'));

        $missing->assertRedirect();
        $this->assertSame(PranaTransferController::RECIPIENT_UNAVAILABLE, $missingError);
        $missingPage->assertDontSee('Студент с таким email не найден.', false);
        $missingPage->assertDontSee('Секретное Имя Получателя', false);
        $this->assertSame(5, (int) DB::table('users')->where('id', $sender->id)->value('prana_balance'));

        $sent = $this->actingAs($sender)->from(route('student.dashboard'))->post(route('student.prana.transfer'), [
            'email' => $recipient->email,
            'amount' => 1,
        ]);
        $status = $sent->getSession()->get('prana_status');
        $page = $this->actingAs($sender)->get($sent->headers->get('Location') ?: route('student.dashboard'));

        $sent->assertRedirect();
        $this->assertSame('Прана отправлена.', $status);
        $page->assertDontSee('Секретное Имя Получателя', false);
        $this->assertSame(4, (int) DB::table('users')->where('id', $sender->id)->value('prana_balance'));
        $this->assertSame(1, (int) DB::table('users')->where('id', $recipient->id)->value('prana_balance'));
    }

    private function student(string $email, int $balance, ?string $name = null): User
    {
        $user = User::factory()->create(array_filter([
            'email' => $email,
            'name' => $name,
        ], fn ($value) => $value !== null));
        DB::table('users')->where('id', $user->id)->update(['prana_balance' => $balance]);

        return $user->fresh();
    }
}
