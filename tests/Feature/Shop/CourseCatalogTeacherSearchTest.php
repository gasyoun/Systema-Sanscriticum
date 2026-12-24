<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Livewire\Shop\CourseCatalog;
use App\Models\Course;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/** H7589: free-text поиск каталога матчит и преподавателя (title OR teachers.name). */
class CourseCatalogTeacherSearchTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function search_by_teacher_surname_finds_their_courses(): void
    {
        $teacher = Teacher::factory()->create(['name' => 'Леонов Максим']);
        /** @var Course $course */
        $course = Course::factory()->create(['title' => 'Ранние санскритские рукописи']);
        $course->teachers()->attach($teacher);

        Livewire::test(CourseCatalog::class)
            ->set('search', 'Леонов')
            ->assertSee('Ранние санскритские рукописи');
    }

    /** @test */
    public function search_still_matches_plain_title_and_ignores_unknown_names(): void
    {
        $teacher = Teacher::factory()->create(['name' => 'Леонов Максим']);
        /** @var Course $course */
        $course = Course::factory()->create(['title' => 'Ранние санскритские рукописи']);
        $course->teachers()->attach($teacher);
        Livewire::test(CourseCatalog::class)
            ->set('search', 'Ранние')
            ->assertSee('Ранние санскритские рукописи')
            ->set('search', 'Гагарин')
            ->assertDontSee('Ранние санскритские рукописи');
    }

    public function test_teacher_filter_includes_co_teachers_of_public_catalog_cards(): void
    {
        config([
            'features.membership_private_archives' => true,
            'membership.private_archives.archives' => ['fixture' => ['offer_course_slug' => 'private-fixture']],
        ]);
        $primary = Teacher::factory()->create(['name' => 'Primary fixture']);
        $co = Teacher::factory()->create(['name' => 'Co-teacher fixture']);
        $both = Teacher::factory()->create(['name' => 'Both fixture']);
        $hidden = Teacher::factory()->create(['name' => 'Hidden fixture']);
        $private = Teacher::factory()->create(['name' => 'Private fixture']);
        $mirror = Teacher::factory()->create(['name' => 'Mirror fixture']);
        $course = Course::factory()->create(['title' => 'Public fixture course', 'teacher_id' => $primary->id, 'is_visible' => true]);
        $course->teachers()->attach($co);
        $bothCourse = Course::factory()->create(['teacher_id' => $both->id, 'is_visible' => true]);
        $bothCourse->teachers()->attach($both);
        Course::factory()->create(['is_visible' => false])->teachers()->attach($hidden);
        Course::factory()->create(['slug' => 'private-fixture', 'is_visible' => true])->teachers()->attach($private);
        Course::factory()->create(['recording_of_course_id' => $course->id, 'is_visible' => true])->teachers()->attach($mirror);

        $response = $this->get('/online')->assertOk();
        $page = new Crawler($response->getContent());
        $select = $page->filterXPath('//select[@*[name()="wire:model.live"]="teacherId"]');
        $this->assertCount(1, $select);
        foreach ([$primary, $co, $both] as $teacher) {
            $this->assertCount(1, $select->filter('option[value="'.$teacher->id.'"]'));
        }
        foreach ([$hidden, $private, $mirror] as $teacher) {
            $this->assertCount(0, $select->filter('option[value="'.$teacher->id.'"]'));
        }
        Livewire::test(CourseCatalog::class)->set('teacherId', (string) $co->id)
            ->assertSee($course->title);
    }

    /** @test */
    public function search_matches_a_course_whose_main_teacher_fk_matches(): void
    {
        $teacher = Teacher::factory()->create(['name' => 'Леонов Максим Владимирович']);
        $course = Course::factory()->create([
            'title' => 'Ведийская литература (2026)',
            'teacher_id' => $teacher->id,
        ]);
        $this->assertSame(0, DB::table('course_teacher')->count());

        Livewire::test(CourseCatalog::class)
            ->set('search', 'Леонов')
            ->assertSee('Ведийская литература (2026)');
    }
}
