<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CourseWaitlistItemResource;
use App\Models\CourseWaitlistItem;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class CourseWaitlistSeasonFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_can_filter_by_the_same_seasons_available_in_the_editor(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $manager = User::factory()->create(['role' => Roles::MANAGER]);
        foreach ([
            '2027-spring' => 'Тестовый набор весной 2027',
            '2028-january' => 'Тестовый набор в январе 2028',
            '2028-spring' => 'Тестовый набор весной 2028',
        ] as $season => $title) {
            CourseWaitlistItem::create([
                'slug' => 'fixture-'.$season,
                'course_title' => $title,
                'teacher_name' => 'Тестовый преподаватель',
                'status' => 'collecting',
                'kind' => 'other',
                'season' => $season,
            ]);
        }

        $url = CourseWaitlistItemResource::getUrl('index', panel: 'admin');
        $list = $this->actingAs($manager)->get($url)->assertOk()
            ->assertSeeText('Тестовый набор весной 2027')
            ->assertSeeText('Тестовый набор в январе 2028')
            ->assertSeeText('Тестовый набор весной 2028');

        $select = new Crawler($list->getContent());
        $this->assertSame(1, $select->filter('select option[value="2027-spring"]')->count());
        $this->assertSame(1, $select->filter('select option[value="2028-january"]')->count());
        $this->assertSame(1, $select->filter('select option[value="2028-spring"]')->count());

        $this->get($url.'?'.http_build_query(['tableFilters' => ['season' => ['value' => '2028-spring']]]))
            ->assertOk()
            ->assertSeeText('Тестовый набор весной 2028')
            ->assertDontSeeText('Тестовый набор весной 2027')
            ->assertDontSeeText('Тестовый набор в январе 2028');

        Queue::assertNothingPushed();
    }
}
