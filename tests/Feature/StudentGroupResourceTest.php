<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\StudentGroupResource;
use App\Filament\Resources\StudentGroupResource\Pages\ListStudentGroups;
use App\Filament\Resources\StudentGroupResource\Pages\ViewStudentGroup;
use App\Filament\Resources\StudentGroupResource\RelationManagers\StudentsRelationManager;
use App\Models\Course;
use App\Models\Group;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class StudentGroupResourceTest extends TestCase
{
    use RefreshDatabase;

    private function makeTeacher(string $email): array
    {
        $teacher = Teacher::create(['name' => 'Препод '.$email, 'email' => $email]);
        $teacherUser = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]);

        return [$teacher, $teacherUser];
    }

    /** Группа с курсом преподавателя и набором учеников. */
    private function makeGroupForTeacher(Teacher $teacher, int $students = 0): Group
    {
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        $group = Group::create(['name' => 'Группа '.uniqid()]);
        $group->courses()->attach($course->id);

        for ($i = 0; $i < $students; $i++) {
            $group->users()->attach(User::factory()->create()->id);
        }

        return $group;
    }

    /** @test */
    public function teacher_sees_only_groups_of_their_courses(): void
    {
        [$teacherA, $teacherAUser] = $this->makeTeacher('a@example.test');
        [$teacherB] = $this->makeTeacher('b@example.test');

        $groupA = $this->makeGroupForTeacher($teacherA, students: 2);
        $groupB = $this->makeGroupForTeacher($teacherB, students: 3);

        $this->actingAs($teacherAUser);
        $ids = StudentGroupResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($ids->contains($groupA->id));
        $this->assertFalse($ids->contains($groupB->id), 'Препод A не должен видеть группу курса препода B.');
    }

    /** @test */
    public function teacher_cannot_view_foreign_group(): void
    {
        [$teacherA, $teacherAUser] = $this->makeTeacher('a@example.test');
        [$teacherB] = $this->makeTeacher('b@example.test');

        $own = $this->makeGroupForTeacher($teacherA);
        $foreign = $this->makeGroupForTeacher($teacherB);

        $this->actingAs($teacherAUser);

        $this->assertTrue(StudentGroupResource::canView($own));
        $this->assertFalse(StudentGroupResource::canView($foreign));
    }

    /** @test */
    public function teacher_without_teacher_id_sees_nothing(): void
    {
        [$teacher] = $this->makeTeacher('a@example.test');
        $this->makeGroupForTeacher($teacher, students: 1);

        $orphan = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => null]);
        $this->actingAs($orphan);

        $this->assertSame(0, StudentGroupResource::getEloquentQuery()->count());
    }

    /** @test */
    public function resource_is_read_only_for_teachers(): void
    {
        [$teacher, $teacherUser] = $this->makeTeacher('a@example.test');
        $this->makeGroupForTeacher($teacher);

        $this->actingAs($teacherUser);

        $this->assertFalse(StudentGroupResource::canCreate());
        $this->assertFalse(StudentGroupResource::canEdit($teacher));
        $this->assertFalse(StudentGroupResource::canDelete($teacher));
    }

    public function test_teacher_can_search_group_list_by_course_or_group_name(): void
    {
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();

        [$teacher, $teacherUser] = $this->makeTeacher('group-search@example.test');
        $alpha = Group::create(['name' => 'Группа Альфа']);
        $beta = Group::create(['name' => 'Группа Бета']);
        foreach ([
            ['Ведическая фонетика', $alpha],
            ['Практическая фонетика', $alpha],
            ['Классический синтаксис', $beta],
        ] as [$title, $group]) {
            $course = Course::factory()->create(['title' => $title, 'teacher_id' => $teacher->id]);
            $group->courses()->attach($course->id);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($teacherUser);
        $url = StudentGroupResource::getUrl('index');

        $component = Livewire::test(ListStudentGroups::class)->assertCanSeeTableRecords([$alpha, $beta]);
        $records = $component->instance()->getTableRecords();
        $this->assertSame(2, $records->firstWhere('id', $alpha->id)->courses->count());
        foreach ($records as $record) {
            foreach ($record->courses as $course) {
                $this->assertEqualsCanonicalizing(['id', 'title'], array_keys($course->getAttributes()));
            }
        }
        $resolved = $component->instance()->getTableRecord((string) $alpha->id);
        $this->assertArrayHasKey('description', $resolved->courses->first()->getAttributes());

        foreach ([
            'фонетика' => ['Группа Альфа'],
            'Альфа' => ['Группа Альфа'],
            'эпиграфика' => [],
        ] as $query => $expected) {
            $response = $this->get($url.'?tableSearch='.rawurlencode($query))->assertOk();
            $page = new Crawler($response->getContent());
            $names = $page->filter('tbody .fi-table-cell-name')->each(fn (Crawler $cell): string => $cell->text());
            $this->assertSame($expected, $names, 'Результаты поиска: '.$query);
            $response->assertSee('placeholder="Поиск по группе или курсу"', false);

            if ($expected !== []) {
                $response->assertSeeText('Ведическая фонетика')
                    ->assertSeeText('Практическая фонетика');
            }
        }
    }

    public function test_teacher_roster_projects_display_fields_and_keeps_membership_and_search(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        [$teacher, $teacherUser] = $this->makeTeacher('roster-projection@example.test');
        [$foreignTeacher] = $this->makeTeacher('foreign-roster@example.test');
        $group = $this->makeGroupForTeacher($teacher);
        $foreign = $this->makeGroupForTeacher($foreignTeacher);
        $alpha = User::factory()->create(['name' => 'A fixture roster', 'email' => 'alpha-roster@example.test', 'last_activity_at' => '2026-12-01 10:00:00']);
        $beta = User::factory()->create(['name' => 'B fixture roster', 'email' => 'beta-roster@example.test', 'last_activity_at' => null]);
        $left = User::factory()->create(['name' => 'Former fixture roster']);
        $other = User::factory()->create(['name' => 'Foreign fixture roster']);
        $group->users()->attach([$beta->id, $alpha->id]);
        $group->users()->attach($left->id, ['left_at' => now()->subMonth()]);
        $foreign->users()->attach($other->id);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($teacherUser);
        $this->get(StudentGroupResource::getUrl('view', ['record' => $group]))->assertOk()
            ->assertSeeText($group->name);

        DB::enableQueryLog();
        try {
            $table = Livewire::test(StudentsRelationManager::class, [
                'ownerRecord' => $group,
                'pageClass' => ViewStudentGroup::class,
            ])->assertOk()
                ->assertCanSeeTableRecords([$alpha, $beta])
                ->assertCanNotSeeTableRecords([$left, $other])
                ->assertSeeText($alpha->email)
                ->assertSeeText($beta->email)
                ->assertSeeText('01.12.2026 10:00');

            $rows = $table->instance()->getTableRecords()->getCollection();
            $rosterSelects = collect(DB::getQueryLog())->pluck('query')->filter(
                fn (string $sql): bool => preg_match('/select .*from [`"]users[`"] inner join [`"]group_user[`"]/i', $sql) === 1,
            );
        } finally {
            DB::disableQueryLog();
        }
        $this->assertNotEmpty($rosterSelects);
        $this->assertFalse($rosterSelects->contains(fn (string $sql): bool => preg_match('/[`"]users[`"]\.\*/', $sql) === 1));
        $this->assertSame([$alpha->id, $beta->id], $rows->modelKeys());
        foreach ([$alpha, $beta] as $student) {
            $row = $rows->find($student->id);
            $this->assertArrayNotHasKey('password', $row->getAttributes());
            $this->assertArrayNotHasKey('remember_token', $row->getAttributes());
            $this->assertEqualsCanonicalizing(array_values(array_unique(array_merge(
                Schema::getColumnListing('group_user'), ['id', 'name', 'email', 'last_activity_at'],
            ))), array_keys($row->getAttributes()));
            $this->assertSame($student->name, $row->name);
            $this->assertSame($student->email, $row->email);
            $this->assertEquals($student->last_activity_at, $row->last_activity_at);
            $this->assertEquals($group->activeUsers()->findOrFail($student->id)->pivot->getAttributes(), $row->pivot->getAttributes());
            // Record resolution stays full and unchanged; the relation table has no write actions.
            $this->assertArrayHasKey('password', $table->instance()->getTableRecord((string) $student->id)->getAttributes());
        }

        $table->searchTable('alpha-roster@example.test')->assertCanSeeTableRecords([$alpha])
            ->assertCanNotSeeTableRecords([$beta, $left, $other])
            ->searchTable('B fixture roster')->assertCanSeeTableRecords([$beta])
            ->assertCanNotSeeTableRecords([$alpha, $left, $other])
            ->searchTable('')->sortTable('name', 'desc')->assertCanSeeTableRecords([$beta, $alpha], inOrder: true);

        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    /** @test */
    public function pages_render_for_teacher(): void
    {
        [$teacher, $teacherUser] = $this->makeTeacher('a@example.test');
        $group = $this->makeGroupForTeacher($teacher, students: 2);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($teacherUser);

        Livewire::test(ListStudentGroups::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$group]);

        Livewire::test(ViewStudentGroup::class, ['record' => $group->getRouteKey()])
            ->assertOk();

        Livewire::test(StudentsRelationManager::class, [
            'ownerRecord' => $group,
            'pageClass' => ViewStudentGroup::class,
        ])->assertOk()->assertCanSeeTableRecords($group->users);
    }
}
