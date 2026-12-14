<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use App\Support\BuhlerLessonPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class BuhlerBlockClubGateCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Tariff $tariff;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.buhler_block_club_gate', true);
        config()->set('membership.buhler_block_gate.user_ids', '5837');

        $this->student = User::factory()->create();
        $this->student->id = 5837;
        $this->student->save();

        $course = Course::factory()->create(['slug' => BuhlerLessonPages::COURSE_SLUG]);
        $course->groups()->attach(Group::factory()->create()->id);

        $this->tariff = Tariff::create([
            'course_id' => $course->id,
            'title' => 'Блок 13',
            'type' => 'block',
            'block_number' => 13,
            'price' => 8000,
            'is_active' => true,
        ]);
    }

    public function test_checkout_page_refuses_block_13(): void
    {
        $response = $this->actingAs($this->student)->get(route('checkout.show', $this->tariff));

        $response->assertRedirect();
        $response->assertSessionHasErrors('tariff_id');
        $this->assertSame(0, Payment::count());
    }

    public function test_payment_create_refuses_before_creating_a_payment(): void
    {
        $response = $this->actingAs($this->student)->post(route('payment.create'), [
            'tariff_id' => $this->tariff->id,
            'oferta_accepted' => 1,
            'pd_consent' => 1,
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('tariff_id');
        $this->assertSame(0, Payment::count());
    }
}
