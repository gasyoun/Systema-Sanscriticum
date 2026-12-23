<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CourseResource;
use App\Filament\Resources\CourseResource\Pages\ListCourses;
use App\Models\Course;
use App\Models\CourseFavorite;
use App\Models\Group;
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

class CourseListPayloadProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_course_list_projects_payload_without_changing_full_lookup_or_scope(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config(['features.schedule_full_post' => false]);
        $teacher = Teacher::create(['name' => 'Fixture teacher', 'email' => 'fixture-course-list@example.test']);
        $otherTeacher = Teacher::create(['name' => 'Fixture other teacher', 'email' => 'fixture-other-list@example.test']);
        $largeNotes = str_repeat('Synthetic course notes ', 1500);
        $largeAudience = ['fixture' => str_repeat('Synthetic audience ', 1000)];
        $own = Course::factory()->create([
            'title' => 'Alpha fixture course', 'teacher_id' => $teacher->id,
            'description' => 'Fixture description one', 'teacher_notes' => $largeNotes,
            'audience' => $largeAudience, 'is_active' => true, 'is_visible' => false,
            'is_elective' => true, 'guest_visit_enabled' => false,
        ])->fresh();
        $co = Course::factory()->create([
            'title' => 'Beta fixture course', 'teacher_id' => $otherTeacher->id,
            'description' => 'Fixture description two', 'teacher_notes' => $largeNotes,
            'audience' => $largeAudience, 'is_active' => false, 'is_visible' => true,
            'is_elective' => false, 'guest_visit_enabled' => true,
        ])->fresh();
        $co->teachers()->attach($teacher->id);
        $foreign = Course::factory()->create(['title' => 'Foreign fixture course', 'teacher_id' => $otherTeacher->id]);
        $groups = [Group::create(['name' => 'Fixture group one']), Group::create(['name' => 'Fixture group two'])];
        $own->groups()->attach(collect($groups)->pluck('id')->all());
        $co->groups()->attach($groups[1]->id);
        $student = User::factory()->create();
        CourseFavorite::create(['user_id' => $student->id, 'course_id' => $own->id]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));
        $this->get(CourseResource::getUrl('index'))->assertOk()
            ->assertSeeText($own->title)->assertSeeText($co->title)
            ->assertSeeText('Fixture description one')->assertSeeText('Fixture group one')
            ->assertDontSeeText($foreign->title)->assertDontSeeText('Synthetic course notes');

        $table = Livewire::test(ListCourses::class)->assertCanSeeTableRecords([$own, $co])
            ->assertCanNotSeeTableRecords([$foreign]);
        $rows = $table->instance()->getTableRecords()->getCollection();
        $fullBytes = 0;
        $listBytes = 0;
        foreach ([$own, $co] as $course) {
            $row = $rows->find($course->id);
            $this->assertArrayNotHasKey('teacher_notes', $row->getAttributes());
            $this->assertArrayNotHasKey('audience', $row->getAttributes());
            $this->assertEqualsCanonicalizing([
                'id', 'teacher_id', 'title', 'description', 'slug', 'is_elective', 'is_visible',
                'is_active', 'guest_visit_enabled', 'favorites_count',
            ], array_keys($row->getAttributes()));
            foreach (['id', 'teacher_id', 'title', 'description', 'slug', 'is_elective', 'is_visible', 'is_active', 'guest_visit_enabled'] as $field) {
                $this->assertSame($course->{$field}, $row->{$field});
            }
            $this->assertSame($course->favorites()->count(), (int) $row->favorites_count);
            $this->assertTrue(CourseResource::canEdit($row));
            $this->assertTrue($row->relationLoaded('groups'));
            $this->assertSame($course->groups()->pluck('groups.id')->all(), $row->groups->modelKeys());
            foreach ($row->groups as $group) {
                $this->assertEqualsCanonicalizing(['id', 'name'], array_keys($group->getAttributes()));
                $this->assertEquals($course->groups()->findOrFail($group->id)->pivot->getAttributes(), $group->pivot->getAttributes());
            }
            $listBytes += strlen(serialize($row->getAttributes()));
            $resolved = $table->instance()->getTableRecord((string) $course->id);
            $this->assertSame($largeNotes, $resolved->teacher_notes);
            $this->assertSame($largeAudience, $resolved->audience);
            $fullBytes += strlen(serialize($resolved->getAttributes()));
            $this->assertArrayHasKey('created_at', $resolved->groups->first()->getAttributes());
            $exportRecord = $table->instance()->getTableQueryForExport()->findOrFail($course->id);
            $this->assertSame($largeNotes, $exportRecord->teacher_notes);
        }
        $this->assertLessThan($fullBytes / 10, $listBytes);

        $table->searchTable('Alpha fixture')->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$co, $foreign])
            ->searchTable('')->filterTable('is_elective', '1')->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$co, $foreign])
            ->removeTableFilter('is_elective')
            ->sortTable('title', 'desc')->assertCanSeeTableRecords([$co, $own], inOrder: true)
            ->sortTable('favorites_count', 'desc')->assertCanSeeTableRecords([$own, $co], inOrder: true)
            ->sortTable('favorites_count', 'asc')->assertCanSeeTableRecords([$co, $own], inOrder: true);

        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }
}
