<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\CourseDesignAssets;
use App\Models\Course;
use App\Models\CourseDesignAsset;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class CourseDesignCompletenessFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_completeness_filters_treat_blank_image_paths_as_missing(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('public');
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));

        $complete = $this->courseWithPaths('Учебный полный комплект', 'fixture/vertical.jpg');
        $empty = $this->courseWithPaths('Учебный пустой путь', '');
        $spaces = $this->courseWithPaths('Учебный пробельный путь', '   ');
        $absent = $this->courseWithPaths('Учебный отсутствующий слот', null);

        $this->assertSame(3, $complete->designReadiness()['done']);
        foreach ([$empty, $spaces, $absent] as $course) {
            $this->assertSame(2, $course->designReadiness()['done']);
        }

        $html = $this->get('/admin/course-design')->assertOk()->getContent();
        $this->assertEqualsCanonicalizing(
            [$complete->title, $empty->title, $spaces->title, $absent->title],
            (new Crawler($html))
                ->filter('.fi-ta-table tbody tr')
                ->each(fn (Crawler $row): string => $row->filter('.fi-ta-text-item-label')->first()->text()),
        );

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $page = new CourseDesignAssets;
        $page->setId('fixture-course-design');
        $page->mountInteractsWithTable();
        $page->bootedInteractsWithTable();

        $page->tableFilters = ['incomplete' => ['value' => '0']];
        $this->assertSame([$complete->title], $page->getFilteredSortedTableQuery()->pluck('title')->all());
        $page->tableFilters = ['incomplete' => ['value' => '1']];
        $this->assertEqualsCanonicalizing(
            [$empty->title, $spaces->title, $absent->title],
            $page->getFilteredSortedTableQuery()->pluck('title')->all(),
        );

        Queue::assertNothingPushed();
    }

    private function courseWithPaths(string $title, ?string $verticalPath): Course
    {
        $course = Course::factory()->create(['title' => $title, 'is_active' => true]);
        foreach (['16:9' => 'fixture/landscape.jpg', '9:16' => $verticalPath, '4:3' => 'fixture/standard.jpg'] as $format => $path) {
            if ($path !== null) {
                CourseDesignAsset::create(['course_id' => $course->id, 'format' => $format, 'disk' => 'public', 'path' => $path]);
            }
        }

        return $course;
    }
}
