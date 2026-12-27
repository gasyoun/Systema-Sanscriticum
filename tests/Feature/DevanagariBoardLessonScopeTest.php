<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DevanagariBoardLessonScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_other_stream_lesson_title_is_not_returned_by_the_board(): void
    {
        $course = Course::factory()->create(['is_active' => true]);
        $groupA = Group::create(['name' => 'Поток A']);
        $groupB = Group::create(['name' => 'Поток B']);
        $course->groups()->attach([$groupA->id, $groupB->id]);
        $foreign = Lesson::factory()->for($course)->create([
            'group_id' => $groupA->id,
            'title' => 'Секрет потока A',
        ]);
        $own = Lesson::factory()->for($course)->create([
            'group_id' => $groupB->id,
            'title' => 'Свой урок потока B',
        ]);

        $student = User::factory()->create();
        $student->groups()->attach($groupB->id);
        Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'tariff' => 'full',
            'status' => 'paid',
        ]);
        $student->groups()->detach($groupA->id);

        $this->actingAs($student)
            ->getJson('/dvaram/propisi/scene?lesson='.$foreign->id)
            ->assertForbidden()
            ->assertDontSee('Секрет потока A');

        $this->actingAs($student)
            ->get('/dvaram/propisi?lesson='.$foreign->id)
            ->assertForbidden()
            ->assertDontSee('Секрет потока A');

        $this->actingAs($student)
            ->getJson('/dvaram/propisi/scene?lesson='.$own->id)
            ->assertOk()
            ->assertJsonPath('lesson.title', 'Свой урок потока B');
    }
}
