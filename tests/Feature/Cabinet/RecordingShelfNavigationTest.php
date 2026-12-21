<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\Course;
use App\Models\CourseMaterial;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class RecordingShelfNavigationTest extends TestCase
{
    use RefreshDatabase;

    private function useHybridCabinet(): void
    {
        config(['features.cabinet_hybrid' => true, 'features.course_library' => true]);
        Http::preventStrayRequests();
        Queue::fake();
    }

    public function test_empty_recordings_shelf_can_return_to_todays_cabinet(): void
    {
        $this->useHybridCabinet();
        $home = $this->actingAs(User::factory()->create())->get('/dvaram')
            ->assertOk()->assertViewIs('student.hybrid.home');
        $menu = (new Crawler($home->getContent()))->filter('aside')->selectLink('Записи');
        $this->assertCount(1, $menu);
        $library = $this->get($menu->attr('href'))->assertOk()
            ->assertViewIs('student.hybrid.library')->assertSee('Пока нет записей на полке');
        $page = new Crawler($library->getContent());
        $this->assertCount(0, $page->filter('main [data-shelf-card]'));
        $this->assertCount(0, $page->filter('main input[type="search"], main select, main nav[aria-label*="Pagination"]'));
        $back = $page->filter('aside')->selectLink('Сегодня');
        $this->assertCount(1, $back);
        $this->get($back->attr('href'))->assertOk()->assertViewIs('student.hybrid.home');
    }

    public function test_owned_course_with_only_literature_opens_the_course_from_its_recordings_card(): void
    {
        $this->useHybridCabinet();
        $group = Group::factory()->create();
        $student = User::factory()->create();
        $student->groups()->attach($group);
        $materialCourse = Course::factory()->create([
            'title' => 'Синтетический курс с литературой без уроков', 'slug' => 'recording-material-only-fixture',
            'format' => 'recorded', 'is_active' => true, 'is_visible' => true,
        ]);
        $normalCourse = Course::factory()->create([
            'title' => 'Синтетический курс с уроком', 'slug' => 'recording-with-lesson-fixture',
            'format' => 'recorded', 'is_active' => true, 'is_visible' => true,
        ]);
        $materialCourse->groups()->attach($group);
        $normalCourse->groups()->attach($group);
        Lesson::factory()->for($normalCourse)->free()->create(['group_id' => $group->id]);
        CourseMaterial::create([
            'course_id' => $materialCourse->id, 'title' => 'Синтетическое пособие курса без уроков',
            'source_url' => 'https://example.test/synthetic-course-bibliography.pdf', 'kind' => 'pdf', 'is_visible' => true,
        ]);

        $library = $this->actingAs($student)->get('/library')->assertOk()->assertViewIs('student.hybrid.library');
        $page = new Crawler($library->getContent());
        $this->assertCount(2, $page->filter('main [data-shelf-card="owned"]'));
        $normal = $page->filter('[data-course-id="'.$normalCourse->id.'"][data-shelf-card="owned"]');
        $this->assertSame(route('student.course', $normalCourse->slug), $normal->selectLink('Открыть')->attr('href'));
        $card = $page->filter('[data-course-id="'.$materialCourse->id.'"][data-shelf-card="owned"]');
        $name = $card->selectLink($materialCourse->title);
        $cta = $card->selectLink('Открыть');
        $this->assertCount(1, $name);
        $this->assertCount(1, $cta);
        $expectedCourse = route('student.course', $materialCourse->slug);
        $this->assertSame($expectedCourse, $name->attr('href'));

        $coursePage = $this->get($name->attr('href'))->assertOk()->assertViewIs('student.hybrid.course');
        $libraryLink = (new Crawler($coursePage->getContent()))->filter('#tab-materialy')->selectLink('Библиотека курса');
        $this->assertCount(1, $libraryLink);
        $this->get($libraryLink->attr('href'))->assertOk()->assertViewIs('student.course-library')
            ->assertSee('Синтетическое пособие курса без уроков');

        $this->assertSame($expectedCourse, $cta->attr('href'));
        $this->get($cta->attr('href'))->assertOk()->assertViewIs('student.hybrid.course');
    }
}
