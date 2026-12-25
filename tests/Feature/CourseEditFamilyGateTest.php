<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CourseResource\Pages\EditCourse;
use App\Models\Course;
use App\Models\Group;
use App\Models\LandingPage;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use App\Support\StatusBlock;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CourseEditFamilyGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_course_form_hides_stream_family(): void
    {
        [$teacherUser, $course] = $this->teacherCourse();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->assertOk()
            ->assertDontSee('Семья потоков')
            ->assertSee('Доступен студентам в ЛК');
    }

    public function test_teacher_save_cannot_move_a_public_status_landing(): void
    {
        [$teacherUser, $course, $landing, $victimGroup, $ownGroup] = $this->teacherCourse(withLanding: true);

        $before = StatusBlock::resolveGroup(StatusBlock::data($landing->content));
        $this->assertSame($victimGroup->id, $before?->id);

        $this->get('/'.$landing->slug)
            ->assertOk()
            ->assertSee('до запуска нужно ещё 8 участников')
            ->assertDontSee('до запуска нужно ещё 3 участника');

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->set('data.title', 'Свой поток после правки')
            ->set('data.course_family', 'kashmir-family')
            ->call('save')
            ->assertHasNoFormErrors();

        $course->refresh();

        $this->assertSame('Свой поток после правки', $course->title);
        $this->assertSame('svoi-family', $course->course_family);

        $after = StatusBlock::resolveGroup(StatusBlock::data($landing->fresh()->content));
        $this->assertSame($victimGroup->id, $after?->id);

        $this->get('/'.$landing->slug)
            ->assertOk()
            ->assertSee('до запуска нужно ещё 8 участников')
            ->assertDontSee('до запуска нужно ещё 3 участника');
    }

    public function test_admin_can_still_set_the_stream_family(): void
    {
        [, $course] = $this->teacherCourse();
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->assertOk()
            ->assertSee('Семья потоков')
            ->set('data.course_family', 'kashmir-family')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('kashmir-family', $course->fresh()->course_family);
    }

    /**
     * @return array{0: User, 1: Course, 2?: LandingPage, 3?: Group, 4?: Group}
     */
    private function teacherCourse(bool $withLanding = false): array
    {
        $teacher = Teacher::factory()->create();
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
        $course = Course::factory()->create([
            'title' => 'Свой поток',
            'slug' => 'svoi-potok',
            'teacher_id' => $teacher->id,
            'course_family' => 'svoi-family',
            'is_visible' => true,
            'is_active' => true,
        ]);

        if (! $withLanding) {
            return [$teacherUser, $course];
        }

        $victimCourse = Course::factory()->create([
            'title' => 'Чужой поток',
            'slug' => 'chuzhoi-potok',
            'course_family' => 'kashmir-family',
            'is_visible' => true,
            'is_active' => true,
        ]);
        $victimGroup = Group::create([
            'name' => 'Чужая группа',
            'slug' => 'chuzhaya-gruppa',
            'status' => 'forming',
            'min_size' => 8,
            'planned_start_date' => today()->addDays(20),
        ]);
        $victimCourse->groups()->attach($victimGroup->id);

        $ownGroup = Group::create([
            'name' => 'Своя группа',
            'slug' => 'svoiia-gruppa',
            'status' => 'forming',
            'min_size' => 3,
            'planned_start_date' => today()->addDays(2),
        ]);
        $course->groups()->attach($ownGroup->id);

        $landing = LandingPage::create([
            'title' => 'Кашмир',
            'slug' => 'kashmir-status-gate',
            'is_active' => true,
            'content' => [['type' => 'status_block', 'data' => ['course_family' => 'kashmir-family']]],
        ]);

        return [$teacherUser, $course, $landing, $victimGroup, $ownGroup];
    }
}
