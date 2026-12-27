<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Models\Lesson;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/**
 * H2886: ключ полки открывает содержимое, coversCourse оставляет курс видимым.
 */
final class ClubShelfBlockGateTest extends MembershipTestCase
{
    public function test_block_scope_opens_that_block_and_closes_the_next_lesson(): void
    {
        $user = User::factory()->create();
        $this->payClub($user);
        $user = $user->fresh();

        $this->shelfCourse->forceFill(['club_access_key' => 'block_1'])->save();
        $this->shelfLesson->forceFill(['youtube_url' => 'https://youtu.be/blockOneGate'])->save();
        $second = $this->lessonInBlock(2, 'Урок второго блока полки', 'blockTwoGate');

        $this->actingAs($user)
            ->get(route('student.course', $this->shelfCourse->slug))
            ->assertOk()
            ->assertSee('Урок второго блока полки', false);

        $this->actingAs($user)
            ->get(route('student.lesson', [$this->shelfCourse->slug, $this->shelfLesson->id]))
            ->assertOk();

        $this->actingAs($user)
            ->get(route('student.recording.gate', [$this->shelfCourse->slug, $this->shelfLesson->id, 'youtube']))
            ->assertRedirect();

        $this->actingAs($user)
            ->get(route('student.lesson', [$this->shelfCourse->slug, $second->id]))
            ->assertRedirect(route('student.course', $this->shelfCourse->slug));

        $this->actingAs($user)
            ->get(route('student.recording.gate', [$this->shelfCourse->slug, $second->id, 'youtube']))
            ->assertNotFound();

        $this->actingAs($user)
            ->get(route('student.lesson.transcript', [$this->shelfCourse->slug, $second->id]))
            ->assertNotFound();

        Sanctum::actingAs($user);
        $lessons = collect($this->getJson('/api/v1/courses/'.$this->shelfCourse->slug.'/lessons')->assertOk()->json('lessons'))
            ->keyBy('id');

        $this->assertFalse((bool) $lessons[$this->shelfLesson->id]['locked']);
        $this->assertTrue((bool) $lessons[$second->id]['locked']);
    }

    public function test_full_shelf_key_still_opens_the_next_block(): void
    {
        $user = User::factory()->create();
        $this->payClub($user);
        $second = $this->lessonInBlock(2, 'Урок полной полки', 'fullShelfTwo');

        $this->actingAs($user->fresh())
            ->get(route('student.lesson', [$this->shelfCourse->slug, $second->id]))
            ->assertOk()
            ->assertSee('Урок полной полки', false);

        $this->actingAs($user->fresh())
            ->get(route('student.recording.gate', [$this->shelfCourse->slug, $second->id, 'youtube']))
            ->assertRedirect();
    }

    public function test_non_member_still_cannot_open_a_shelf_lesson(): void
    {
        $user = User::factory()->create();
        $this->shelfCourse->forceFill(['club_access_key' => 'block_1'])->save();

        $this->actingAs($user)
            ->get(route('student.lesson', [$this->shelfCourse->slug, $this->shelfLesson->id]))
            ->assertRedirect();
    }

    private function lessonInBlock(int $block, string $title, string $youtubeId): Lesson
    {
        return Lesson::factory()->create([
            'course_id' => $this->shelfCourse->id,
            'group_id' => $this->shelfLesson->group_id,
            'block_number' => $block,
            'sort_order' => $block,
            'title' => $title,
            'is_free' => false,
            'is_published' => true,
            'youtube_url' => 'https://youtu.be/'.$youtubeId,
        ]);
    }
}
