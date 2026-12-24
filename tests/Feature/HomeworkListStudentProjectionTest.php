<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\HomeworkSubmissionResource;
use App\Filament\Resources\HomeworkSubmissionResource\Pages\ListHomeworkSubmissions;
use App\Models\Course;
use App\Models\HomeworkSubmission;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class HomeworkListStudentProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_queue_only_hydrates_student_id_and_name(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $student = User::factory()->create(['name' => 'Учебный автор работы']);
        $draftStudent = User::factory()->create(['name' => 'Учебный автор черновика']);
        $course = Course::factory()->create(['title' => 'Учебный курс']);
        $lesson = Lesson::factory()->for($course)->create(['title' => 'Учебный урок']);
        $submission = HomeworkSubmission::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'status' => HomeworkSubmission::STATUS_SUBMITTED,
            'last_activity_at' => now(),
        ]);
        $draft = HomeworkSubmission::create([
            'user_id' => $draftStudent->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'status' => HomeworkSubmission::STATUS_DRAFT,
            'last_activity_at' => now(),
        ]);
        $before = $submission->fresh()->getAttributes();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin)->get(HomeworkSubmissionResource::getUrl('index'))->assertOk()
            ->assertSeeText($student->name)
            ->assertSeeText($course->title)
            ->assertSeeText($lesson->title)
            ->assertDontSeeText($draftStudent->name);
        $component = Livewire::test(ListHomeworkSubmissions::class)
            ->assertCanSeeTableRecords([$submission])
            ->assertCanNotSeeTableRecords([$draft]);
        $row = $component->instance()->getTableRecords()->first();
        $this->assertSame($submission->id, $row->id);
        $this->assertSame($student->name, $row->user->name);
        $this->assertEqualsCanonicalizing(['id', 'name'], array_keys($row->user->getAttributes()));

        // Individual actions retain the normal unprojected record query.
        $resolved = $component->instance()->getTableRecord((string) $submission->id);
        $this->assertSame($student->name, $resolved->user->name);
        $this->assertArrayHasKey('email', $resolved->user->getAttributes());
        $this->assertSame($before, $submission->fresh()->getAttributes());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
