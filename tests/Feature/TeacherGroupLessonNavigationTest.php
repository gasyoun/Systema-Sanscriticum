<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\LessonResource;
use App\Filament\Resources\LessonResource\Pages\ListLessons;
use App\Filament\Resources\StudentGroupResource;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class TeacherGroupLessonNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_can_find_a_lesson_after_switching_between_own_courses(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $teacher = Teacher::create(['name' => 'Преподаватель фикстуры', 'email' => 'teacher@example.test']);
        $user = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]);
        $a = Course::factory()->create(['title' => 'Курс Альфа', 'teacher_id' => $teacher->id]);
        $b = Course::factory()->create(['title' => 'Курс Бета', 'teacher_id' => $teacher->id]);
        $ga = Group::factory()->create(['name' => 'Синтетическая группа Альфа']);
        $gb = Group::factory()->create(['name' => 'Синтетическая группа Бета']);
        $a->groups()->attach($ga);
        $b->groups()->attach($gb);
        $la = Lesson::factory()->for($a)->create(['group_id' => $ga->id, 'title' => 'Урок Альфа']);
        $lb = Lesson::factory()->for($b)->create(['group_id' => $gb->id, 'title' => 'Урок Бета']);

        $filamentGroups = $this->actingAs($user)->get(StudentGroupResource::getUrl())
            ->assertOk()->assertSee($ga->name)->assertSee($gb->name);
        $nav = new Crawler($filamentGroups->getContent());
        $coursePage = LessonResource::getUrl();
        $courseNavLinks = $nav->filter('a')->reduce(fn (Crawler $anchor): bool => $anchor->attr('href') === $coursePage && trim($anchor->text()) === 'Уроки');
        $this->assertGreaterThan(0, $courseNavLinks->count(), 'The real teacher menu has the Lessons link.');
        $this->get($courseNavLinks->first()->attr('href'))->assertOk();

        Livewire::test(ListLessons::class)
            ->set('tableFilters.course_id.value', (string) $b->id)
            ->assertCanSeeTableRecords([$lb]);
        $probe = Livewire::test(ListLessons::class)
            ->set('tableFilters.course_id.value', (string) $a->id)
            ->set('tableFilters.group_id.value', (string) $ga->id)
            ->assertCanSeeTableRecords([$la])
            ->assertCanNotSeeTableRecords([$lb])
            ->set('tableFilters.course_id.value', (string) $b->id)
            ->assertSet('tableFilters.course_id.value', (string) $b->id);
        $this->assertSame([$lb->id], $probe->instance()->getTableRecords()->modelKeys());
        $probe->assertSet('tableFilters.group_id.value', null);
        $probe->set('tableFilters.group_id.value', (string) $gb->id)->assertCanSeeTableRecords([$lb]);
        $page = new Crawler($probe->html());
        $lessonUrl = LessonResource::getUrl('edit', ['record' => $lb]);
        $lessonLinks = $page->filter('a')->reduce(fn (Crawler $anchor): bool => $anchor->attr('href') === $lessonUrl);
        $this->assertGreaterThan(0, $lessonLinks->count());
        $editor = new Crawler($this->get($lessonLinks->first()->attr('href'))->assertOk()->getContent());
        $titles = $editor->filterXPath('//*[@*[name()="wire:snapshot"]]')->each(fn (Crawler $component) => data_get(
            json_decode($component->attr('wire:snapshot'), true, flags: JSON_THROW_ON_ERROR),
            'data.data.0.title',
        ));
        $this->assertContains($lb->title, $titles);
    }

    public function test_common_lessons_filter_is_preserved_when_switching_courses(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $teacher = Teacher::create(['name' => 'Преподаватель фикстуры', 'email' => 'teacher@example.test']);
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));
        $a = Course::factory()->create(['teacher_id' => $teacher->id]);
        $b = Course::factory()->create(['teacher_id' => $teacher->id]);
        $group = Group::factory()->create();
        $b->groups()->attach($group);
        $common = Lesson::factory()->for($b)->create(['group_id' => null]);
        $groupLesson = Lesson::factory()->for($b)->create(['group_id' => $group->id]);

        Livewire::test(ListLessons::class)
            ->set('tableFilters.course_id.value', (string) $a->id)
            ->set('tableFilters.group_id.value', 'none')
            ->set('tableFilters.course_id.value', (string) $b->id)
            ->assertSet('tableFilters.group_id.value', 'none')
            ->assertCanSeeTableRecords([$common])
            ->assertCanNotSeeTableRecords([$groupLesson]);
    }
}
