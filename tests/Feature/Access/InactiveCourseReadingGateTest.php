<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Models\Course;
use App\Models\Payment;
use App\Models\SrsCard;
use App\Models\User;
use App\Support\CourseCohortEntitlement;
use App\Support\StartChteniyaCohort;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Turning off student availability closes the cabinet course page.
 * The cohort readers used to keep serving the paid packs after that archive.
 */
class InactiveCourseReadingGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_archived_cohort_course_closes_the_reader_and_word_save(): void
    {
        [$course, $user] = $this->paidNalaCourse(['is_active' => true, 'is_visible' => true]);

        $this->actingAs($user)
            ->get('/dvaram/reading/kurs/nalopakhyana')
            ->assertOk()
            ->assertSee('Налопакхьяна', false);

        $course->update(['is_active' => false]);

        $this->actingAs($user)
            ->get(route('student.course', $course->slug))
            ->assertNotFound();

        $this->actingAs($user)
            ->get('/dvaram/reading/kurs/nalopakhyana')
            ->assertNotFound()
            ->assertDontSee('Налопакхьяна', false);

        $this->actingAs($user)
            ->get('/dvaram/reading/kurs/nalopakhyana/nala-1')
            ->assertNotFound()
            ->assertDontSee('Mahābhārata', false);

        $this->actingAs($user)
            ->post('/dvaram/reading/kurs/nalopakhyana/nala-1/srs', ['sentence' => 0, 'token' => 0])
            ->assertNotFound();

        $this->assertSame(0, SrsCard::query()->count());
        $this->assertFalse(CourseCohortEntitlement::hasEntitlement($user->fresh(), 'nalopakhyana'));
        $this->assertFalse(
            CourseCohortEntitlement::entitledUsers('nalopakhyana')->pluck('id')->contains($user->id)
        );
    }

    public function test_active_and_hidden_cohort_courses_still_open_the_reader(): void
    {
        [, $active] = $this->paidNalaCourse(['is_active' => true, 'is_visible' => true]);

        $this->actingAs($active)
            ->get('/dvaram/reading/kurs/nalopakhyana/nala-1')
            ->assertOk()
            ->assertSee('Mahābhārata', false);

        [, $hidden] = $this->paidNalaCourse(['is_active' => true, 'is_visible' => false], 'nalopakhyana-hidden');

        $this->actingAs($hidden)
            ->get('/dvaram/reading/kurs/nalopakhyana/nala-1')
            ->assertOk()
            ->assertSee('Mahābhārata', false);
    }

    public function test_archived_start_chteniya_course_closes_the_cohort_reader(): void
    {
        config([
            'features.kosha_reader' => true,
            'features.start_chteniya_cohort' => true,
            'start_chteniya.course_slug' => 'start-chteniya-reading',
        ]);

        $course = Course::factory()->create([
            'slug' => 'start-chteniya-reading',
            'is_active' => true,
            'is_visible' => true,
        ]);
        $user = User::factory()->create();
        $this->pay($user, $course);

        $this->actingAs($user)
            ->get('/dvaram/reading/hitopadesa-0')
            ->assertOk();

        $course->update(['is_active' => false]);

        $this->actingAs($user)
            ->get(route('student.course', $course->slug))
            ->assertNotFound();

        $this->actingAs($user)
            ->get('/dvaram/reading')
            ->assertNotFound();

        $this->actingAs($user)
            ->get('/dvaram/reading/hitopadesa-0')
            ->assertNotFound();

        $this->actingAs($user)
            ->post('/dvaram/reading/hitopadesa-0/srs', ['sentence' => 0, 'token' => 0])
            ->assertNotFound();

        $this->assertFalse(StartChteniyaCohort::hasEntitlement($user->fresh()));
        $this->assertTrue(StartChteniyaCohort::entitledUsers()->isEmpty());
    }

    public function test_active_start_chteniya_course_still_opens_the_cohort_reader(): void
    {
        config([
            'features.kosha_reader' => true,
            'features.start_chteniya_cohort' => true,
            'start_chteniya.course_slug' => 'start-chteniya-reading',
        ]);

        $course = Course::factory()->create([
            'slug' => 'start-chteniya-reading',
            'is_active' => true,
            'is_visible' => false,
        ]);
        $user = User::factory()->create();
        $this->pay($user, $course);

        $this->actingAs($user)
            ->get('/dvaram/reading/hitopadesa-0')
            ->assertOk();
    }

    /**
     * @param  array<string, mixed>  $courseAttrs
     * @return array{0: Course, 1: User}
     */
    private function paidNalaCourse(array $courseAttrs, string $slug = 'nalopakhyana-reading'): array
    {
        config([
            'cohort_courses.nalopakhyana.enabled' => true,
            'cohort_courses.nalopakhyana.course_slug' => $slug,
        ]);

        $course = Course::factory()->create($courseAttrs + ['slug' => $slug]);
        $user = User::factory()->create();
        $this->pay($user, $course);

        return [$course, $user->fresh()];
    }

    private function pay(User $user, Course $course): void
    {
        Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 9990,
            'tariff' => 'full',
            'status' => 'paid',
        ]);
    }
}
