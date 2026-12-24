<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\HomeworkSubmissionResource;
use App\Filament\Resources\HomeworkSubmissionResource\Pages\ListHomeworkSubmissions;
use App\Models\Course;
use App\Models\Group;
use App\Models\HomeworkSubmission;
use App\Models\Lesson;
use App\Models\Teacher;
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

class HomeworkListLessonCourseProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_review_queue_limits_related_payload_while_preserving_grant_policy(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config(['homework.reviewers.enabled' => true]);
        $teacher = Teacher::create(['name' => 'Fixture teacher', 'email' => 'fixture-reviewer@example.test']);
        $foreignTeacher = Teacher::create(['name' => 'Fixture other teacher', 'email' => 'fixture-other-reviewer@example.test']);
        $reviewer = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id, 'name' => 'Fixture reviewer self']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($reviewer);

        $notes = str_repeat('Synthetic course notes ', 1000);
        $content = '<p>'.str_repeat('Synthetic lesson content ', 1000).'</p>';
        $own = Course::factory()->create(['title' => 'Alpha fixture course', 'teacher_id' => $teacher->id, 'teacher_notes' => $notes]);
        $grantedCourse = Course::factory()->create(['title' => 'Beta fixture course', 'teacher_id' => $foreignTeacher->id, 'teacher_notes' => $notes]);
        $group = Group::create(['name' => 'Fixture granted group']);
        $readOnlyGroup = Group::create(['name' => 'Fixture visible-only group']);
        $foreignGroup = Group::create(['name' => 'Fixture foreign group']);
        $grantedCourse->groups()->attach([$group->id, $readOnlyGroup->id, $foreignGroup->id]);
        $group->reviewers()->attach($reviewer->id, ['can_review' => true, 'notify' => false, 'assigned_at' => now()]);
        $readOnlyGroup->reviewers()->attach($reviewer->id, ['can_review' => false, 'notify' => false, 'assigned_at' => now()]);

        $ownLesson = Lesson::factory()->for($own)->create(['title' => 'Fixture own lesson', 'content_html' => $content]);
        $directLesson = Lesson::factory()->for($grantedCourse)->create(['title' => 'Fixture granted lesson', 'group_id' => $group->id, 'content_html' => $content]);
        $generalLesson = Lesson::factory()->for($grantedCourse)->create(['title' => 'Fixture general lesson', 'group_id' => null, 'content_html' => $content]);
        $readOnlyLesson = Lesson::factory()->for($grantedCourse)->create(['title' => 'Fixture read-only lesson', 'group_id' => $readOnlyGroup->id, 'content_html' => $content]);
        $foreignLesson = Lesson::factory()->for($grantedCourse)->create(['title' => 'Fixture foreign lesson', 'group_id' => $foreignGroup->id, 'content_html' => $content]);

        $make = function (Lesson $lesson, string $name, ?Group $membership = null, ?User $student = null, string $status = HomeworkSubmission::STATUS_SUBMITTED): HomeworkSubmission {
            $student ??= User::factory()->create(['name' => $name]);
            if ($membership !== null) {
                $student->groups()->attach($membership->id);
            }

            return HomeworkSubmission::create([
                'user_id' => $student->id, 'course_id' => $lesson->course_id,
                'lesson_id' => $lesson->id, 'status' => $status, 'last_activity_at' => now(),
            ])->fresh();
        };
        $primary = $make($ownLesson, 'Fixture primary author');
        $direct = $make($directLesson, 'Fixture granted author', $group);
        $general = $make($generalLesson, 'Fixture general author', $group);
        $readOnly = $make($readOnlyLesson, 'Fixture readonly author', $readOnlyGroup);
        $foreign = $make($foreignLesson, 'Fixture foreign author', $foreignGroup);
        $foreignGeneral = $make($generalLesson, 'Fixture parallel author', $foreignGroup);
        $self = $make($directLesson, 'Fixture reviewer self', $group, $reviewer);
        $draft = $make($ownLesson, 'Fixture draft author', status: HomeworkSubmission::STATUS_DRAFT);

        $visible = [$primary, $direct, $general, $readOnly];
        $excluded = [$foreign, $foreignGeneral, $self, $draft];
        $expectedIds = collect($visible)->pluck('id')->sort()->values()->all();
        $this->assertSame($expectedIds, HomeworkSubmissionResource::getEloquentQuery()->pluck('id')->sort()->values()->all());
        $this->get(HomeworkSubmissionResource::getUrl('index'))->assertOk()
            ->assertSeeText('Fixture primary author')->assertSeeText('Fixture granted author')
            ->assertSeeText('Fixture general author')->assertSeeText('Fixture readonly author')
            ->assertSeeText('Fixture own lesson')->assertSeeText('Fixture granted lesson')
            ->assertDontSeeText('Fixture foreign author')->assertDontSeeText('Fixture parallel author')
            ->assertDontSeeText('Fixture draft author')->assertDontSeeText('Synthetic lesson content');

        $table = Livewire::test(ListHomeworkSubmissions::class)->assertCanSeeTableRecords($visible)
            ->assertCanNotSeeTableRecords($excluded);
        $rows = $table->instance()->getTableRecords()->getCollection();
        $this->assertEqualsCanonicalizing($expectedIds, $rows->modelKeys());
        $fullBytes = 0;
        $listBytes = 0;
        foreach ($visible as $submission) {
            $row = $rows->find($submission->id);
            $this->assertEqualsCanonicalizing(['id', 'name'], array_keys($row->user->getAttributes()));
            $this->assertEqualsCanonicalizing(['id', 'title', 'teacher_id'], array_keys($row->course->getAttributes()));
            $this->assertEqualsCanonicalizing(['id', 'title', 'group_id'], array_keys($row->lesson->getAttributes()));
            $this->assertSame($submission->getAttributes(), $row->getAttributes());
            $this->assertSame($submission->lesson->title, $row->lesson->title);
            $this->assertSame($submission->course->title, $row->course->title);
            $this->assertSame($submission->reviewGroupIds(), $row->reviewGroupIds());
            $this->assertSame($submission->id !== $readOnly->id, HomeworkSubmissionResource::canReview($row));

            $resolved = $table->instance()->getTableRecord((string) $submission->id);
            $this->assertSame($submission->getAttributes(), $resolved->getAttributes());
            $this->assertSame(HomeworkSubmissionResource::canReview($resolved), HomeworkSubmissionResource::canReview($row));
            $this->assertSame($notes, $resolved->course->teacher_notes);
            $this->assertSame($content, $resolved->lesson->content_html);
            $listBytes += strlen(serialize($row->course->getAttributes())) + strlen(serialize($row->lesson->getAttributes()));
            $fullBytes += strlen(serialize($resolved->course->getAttributes())) + strlen(serialize($resolved->lesson->getAttributes()));
        }
        $this->assertLessThan($fullBytes / 10, $listBytes);

        $table->searchTable('Fixture primary author')->assertCanSeeTableRecords([$primary])
            ->assertCanNotSeeTableRecords([$direct, $general, $readOnly, ...$excluded])
            ->searchTable('')->filterTable('course', $grantedCourse->id)
            ->assertCanSeeTableRecords([$direct, $general, $readOnly])
            ->assertCanNotSeeTableRecords([$primary, ...$excluded]);

        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
