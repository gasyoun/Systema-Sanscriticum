<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseMaterialSubmission;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CourseMaterialSubmissionListReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_queue_fetches_only_names_for_the_author_and_reviewer(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $course = Course::factory()->create(['title' => 'Учебный курс очереди', 'description' => str_repeat('x', 8192)]);
        $author = User::factory()->create(['name' => 'Учебный автор']);
        $reviewer = User::factory()->create(['name' => 'Учебный куратор']);
        $manager = User::factory()->create(['role' => Roles::MANAGER]);
        CourseMaterialSubmission::create([
            'course_id' => $course->id,
            'submitted_by_user_id' => $author->id,
            'reviewed_by_user_id' => $reviewer->id,
            'status' => CourseMaterialSubmission::STATUS_IN_PROGRESS,
        ]);

        $courseAttributes = [];
        Course::retrieved(static function (Course $loaded) use ($course, &$courseAttributes): void {
            if ($loaded->id === $course->id) {
                $courseAttributes[] = array_keys($loaded->getAttributes());
            }
        });
        $loaded = [];
        User::retrieved(static function (User $user) use ($author, $reviewer, &$loaded): void {
            if (in_array($user->id, [$author->id, $reviewer->id], true)) {
                $loaded[$user->id][] = array_keys($user->getAttributes());
            }
        });

        $this->actingAs($manager)->get('/admin/course-material-submissions')
            ->assertOk()
            ->assertSee($course->title)
            ->assertSee($author->name)
            ->assertSee($reviewer->name)
            ->assertSee('В работе');

        $this->assertContains(['id', 'title'], $courseAttributes);
        foreach ($courseAttributes as $attributes) {
            $this->assertEmpty(array_diff($attributes, ['id', 'title']));
        }
        $this->assertSame([['id', 'name']], $loaded[$author->id] ?? []);
        $this->assertSame([['id', 'name']], $loaded[$reviewer->id] ?? []);
        Queue::assertNothingPushed();
    }
}
