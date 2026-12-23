<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseWaitlistItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Строка списка ожидания может быть публичной, пока карточка курса скрыта.
 * Витрина ждуна не должна отдавать слаг, обложку и id скрытого курса.
 */
class HiddenWaitlistCourseGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_hidden_bound_course_stays_off_the_waitlist_page(): void
    {
        config([
            'features.waitlist_voting' => true,
            'features.course_favorites' => true,
        ]);

        $hidden = Course::factory()->create([
            'title' => 'Скрытый курс ждуна',
            'slug' => 'hidden-waitlist-bound-course',
            'is_visible' => false,
            'is_active' => true,
            'image_path' => 'covers/hidden-waitlist-bound.jpg',
        ]);
        $visible = Course::factory()->create([
            'title' => 'Открытый курс ждуна',
            'slug' => 'visible-waitlist-bound-course',
            'is_visible' => true,
            'is_active' => true,
        ]);

        CourseWaitlistItem::create([
            'slug' => 'listed-hidden-bound',
            'course_title' => 'Публичная строка скрытого курса',
            'teacher_name' => 'Преподаватель',
            'min_payers' => 8,
            'kind' => 'other',
            'course_id' => $hidden->id,
            'is_listed' => true,
            'status' => CourseWaitlistItem::STATUS_PAYMENT_OPEN,
        ]);
        CourseWaitlistItem::create([
            'slug' => 'listed-visible-bound',
            'course_title' => 'Публичная строка открытого курса',
            'teacher_name' => 'Преподаватель',
            'min_payers' => 8,
            'kind' => 'other',
            'course_id' => $visible->id,
            'is_listed' => true,
            'status' => CourseWaitlistItem::STATUS_PAYMENT_OPEN,
        ]);

        $this->get('/k/'.$hidden->slug)->assertNotFound();

        $this->get(route('shop.waitlist'))
            ->assertOk()
            ->assertSee('Публичная строка скрытого курса', false)
            ->assertDontSee('hidden-waitlist-bound-course', false)
            ->assertDontSee('hidden-waitlist-bound.jpg', false)
            ->assertDontSee('Скрытый курс ждуна', false)
            ->assertDontSee('c:'.$hidden->id, false)
            ->assertSee('Открыта оплата — свяжитесь с куратором', false)
            ->assertSee(route('shop.course.show', $visible->slug), false)
            ->assertSee('c:'.$visible->id, false);
    }

    public function test_vote_region_does_not_echo_a_hidden_course_slug(): void
    {
        config([
            'features.waitlist_voting' => true,
            'features.course_favorites' => true,
        ]);

        $hidden = Course::factory()->create([
            'slug' => 'hidden-waitlist-vote-course',
            'is_visible' => false,
            'is_active' => true,
        ]);
        CourseWaitlistItem::create([
            'slug' => 'listed-hidden-vote',
            'course_title' => 'Голос за скрытый курс',
            'teacher_name' => 'Преподаватель',
            'min_payers' => 8,
            'kind' => 'other',
            'course_id' => $hidden->id,
            'is_listed' => true,
            'status' => CourseWaitlistItem::STATUS_COLLECTING,
        ]);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->postJson(route('shop.waitlist.vote'), [
            'slug' => 'listed-hidden-vote',
            'regions' => ['showcase'],
        ]);

        $response->assertOk()->assertJsonPath('ok', true);
        $html = (string) $response->json('regions.showcase');
        $this->assertStringNotContainsString('hidden-waitlist-vote-course', $html);
        $this->assertStringNotContainsString('c:'.$hidden->id, $html);
        $this->assertStringContainsString('w:listed-hidden-vote', $html);
    }
}
