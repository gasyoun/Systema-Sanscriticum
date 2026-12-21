<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\SupportTopicRuleResource;
use App\Models\SupportTopicRule;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SupportTopicRuleListFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_filters_by_activity_without_changing_the_default_or_search(): void
    {
        Http::preventStrayRequests();
        foreach ([
            ['Учебная тема', 'fixture-active', 10, true],
            ['Учебная тема', 'fixture-disabled', 20, false],
            ['Контроль', 'fixture-control', 30, true],
        ] as [$category, $keyword, $priority, $enabled]) {
            SupportTopicRule::query()->create([
                'category' => $category,
                'keywords' => [$keyword],
                'priority' => $priority,
                'is_enabled' => $enabled,
            ]);
        }

        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        $url = SupportTopicRuleResource::getUrl('index');
        $this->get($url)->assertOk()
            ->assertSeeInOrder(['fixture-active', 'fixture-disabled', 'fixture-control']);

        $on = ['tableFilters' => ['is_enabled' => ['value' => '1']]];
        $this->get($url.'?'.http_build_query($on))->assertOk()
            ->assertSeeInOrder(['fixture-active', 'fixture-control'])
            ->assertDontSeeText('fixture-disabled');

        $off = ['tableFilters' => ['is_enabled' => ['value' => '0']]];
        $this->get($url.'?'.http_build_query($off + ['tableSearch' => 'Учебная']))->assertOk()
            ->assertSeeText('fixture-disabled')
            ->assertDontSeeText('fixture-active')
            ->assertDontSeeText('fixture-control');
    }
}
