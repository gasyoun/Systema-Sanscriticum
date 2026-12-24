<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Widgets\FavoritesByDirectionChart;
use App\Models\Course;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\TestCase;

class FavoritesByDirectionChartTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        Route::get('/_fixture/favorites-directions', fn () => Livewire::mount(
            FavoritesByDirectionChart::class,
            ['lazy' => false],
        ))->middleware(['web', 'auth']);
    }

    public function test_ninth_direction_does_not_count_as_uncategorized(): void
    {
        $owner = User::factory()->create();
        for ($i = 1; $i <= 9; $i++) {
            $this->favorite($owner, [$this->category($i)]);
        }
        $this->addUncategorizedFavorites($owner);

        $data = $this->buckets();
        $this->assertSame(2, $data['Без направления'] ?? 0);
        unset($data['Без направления']);
        $this->assertCount(8, $data);
        $this->assertSame(array_fill(0, 8, 1), array_values($data));
    }

    public function test_multiple_categories_do_not_hide_uncategorized_favorites(): void
    {
        $owner = User::factory()->create();
        $this->favorite($owner, [$this->category(1), $this->category(2), $this->category(3)]);
        $this->addUncategorizedFavorites($owner);

        $data = $this->buckets();
        $this->assertSame(2, $data['Без направления'] ?? 0);
        unset($data['Без направления']);
        ksort($data);
        $this->assertSame([
            'Учебное направление 1' => 1,
            'Учебное направление 2' => 1,
            'Учебное направление 3' => 1,
        ], $data);
    }

    public function test_no_uncategorized_bucket_without_uncategorized_favorites(): void
    {
        $this->assertSame([], $this->buckets());

        $owner = User::factory()->create();
        $this->favorite($owner, [$this->category(1)]);

        $this->assertSame(['Учебное направление 1' => 1], $this->buckets());
    }

    public function test_duplicate_direction_labels_and_reserved_label_do_not_drop_hearts(): void
    {
        $owner = User::factory()->create();
        foreach ([
            ['Дубликат', 'fixture-first', 3],
            ['Дубликат', 'fixture-second', 2],
            ['Без направления', 'fixture-named-no-direction', 4],
            ['Обычное', 'fixture-normal', 1],
        ] as [$name, $slug, $count]) {
            $id = DB::table('categories')->insertGetId(compact('name', 'slug'));
            for ($i = 0; $i < $count; $i++) {
                $this->favorite($owner, [$id]);
            }
        }
        $this->addUncategorizedFavorites($owner);

        $data = $this->buckets();
        $this->assertSame([
            'Без направления (fixture-named-no-direction)' => 4,
            'Дубликат (fixture-first)' => 3,
            'Дубликат (fixture-second)' => 2,
            'Обычное' => 1,
            'Без направления' => 2,
        ], $data);
        $this->assertSame(12, array_sum($data));
    }

    private function category(int $suffix): int
    {
        return DB::table('categories')->insertGetId([
            'name' => 'Учебное направление '.$suffix,
            'slug' => 'fixture-category-'.$suffix,
        ]);
    }

    private function favorite(User $owner, array $categoryIds): void
    {
        $course = Course::factory()->create(['is_visible' => false]);
        $course->categories()->attach($categoryIds);
        DB::table('course_favorites')->insert(['user_id' => $owner->id, 'course_id' => $course->id]);
    }

    private function addUncategorizedFavorites(User $owner): void
    {
        $this->favorite($owner, []);
        DB::table('course_favorites')->insert([
            'user_id' => $owner->id,
            'waitlist_slug' => 'fixture-waitlist-only',
        ]);
    }

    /** @return array<string, int> */
    private function buckets(): array
    {
        $response = $this->get('/_fixture/favorites-directions')->assertOk();
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        $chart = $xpath->query('//*[@x-data and contains(@x-data,"cachedData")]')->item(0);
        $this->assertNotNull($chart);
        $encoded = $chart->getAttribute('x-data');
        $this->assertSame(1, preg_match("/cachedData:\s*JSON\.parse\('([^']*)'\)/", $encoded, $match));
        $data = json_decode(json_decode('"'.$match[1].'"', true, 512, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        return array_combine($data['labels'], array_map('intval', $data['datasets'][0]['data']));
    }
}
