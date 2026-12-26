<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PurchaseReturnNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
    }

    private function payment(User $user, Course $course, string $status): Payment
    {
        return Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 100,
            'tariff' => 'full',
            'status' => $status,
        ]));
    }

    private function enroll(User $user, Course $course): void
    {
        $group = Group::factory()->create();
        $user->groups()->attach($group->id);
        $course->groups()->attach($group->id);
    }

    public function test_confirmed_return_links_to_the_purchased_course_when_already_open_in_the_cabinet(): void
    {
        $user = User::factory()->create();
        $course = Course::factory()->hidden()->create(['title' => 'Пробный курс А']);
        $otherCourse = Course::factory()->create();
        $this->enroll($user, $course);
        $this->enroll($user, $otherCourse);
        $payment = $this->payment($user, $course, 'paid');

        $this->actingAs($user)->get(route('payment.success'))
            ->assertOk()
            ->assertSee('Пробный курс А')
            ->assertSee('Открыть курс')
            ->assertSee('data-testid="payment-learning-next-step" href="'.route('student.course', $course->slug).'"', false)
            ->assertDontSee(route('student.course', $otherCourse->slug));

        $this->get(route('student.course', $course->slug))
            ->assertOk()
            ->assertSee('Пробный курс А');

        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_confirmed_return_keeps_the_cabinet_link_without_an_open_course(): void
    {
        $user = User::factory()->create();
        $course = Course::factory()->create();
        $payment = $this->payment($user, $course, 'paid');

        $this->actingAs($user)->get(route('payment.success'))
            ->assertOk()
            ->assertSee('data-testid="payment-learning-next-step" href="'.route('student.dashboard').'"', false)
            ->assertDontSee(route('student.course', $course->slug));

        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_pending_return_does_not_suggest_a_course_even_if_it_is_already_in_the_cabinet(): void
    {
        $user = User::factory()->create();
        $course = Course::factory()->create();
        $this->enroll($user, $course);
        $payment = $this->payment($user, $course, 'pending');

        $this->actingAs($user)->get(route('payment.success'))
            ->assertOk()
            ->assertSee('Платеж принят')
            ->assertDontSee('payment-learning-next-step')
            ->assertDontSee(route('student.course', $course->slug));

        $this->assertSame('pending', $payment->fresh()->status);
    }
}
