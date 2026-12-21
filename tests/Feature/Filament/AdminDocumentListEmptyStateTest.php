<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\AdminDocumentResource;
use App\Models\AdminDocument;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminDocumentListEmptyStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_filter_and_search_do_not_claim_the_library_is_empty(): void
    {
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        $url = AdminDocumentResource::getUrl('index');
        $all = ['tableFilters' => ['is_active' => ['value' => '']]];
        $allUrl = $url.'?'.http_build_query($all);

        $this->get($allUrl)->assertOk()->assertSeeText('Библиотека пуста');

        $document = AdminDocument::query()->create([
            'title' => 'Учебный устаревший регламент',
            'source_url' => 'https://example.test/fixture-regulation.pdf',
            'is_active' => false,
        ]);

        $this->get($url)->assertOk()
            ->assertDontSeeText($document->title)
            ->assertSeeText('Подходящих файлов не найдено')
            ->assertSeeText('выберите «Все» в фильтре «Актуальность»')
            ->assertDontSeeText('Библиотека пуста');
        $this->get($allUrl)->assertOk()->assertSeeText($document->title);

        $searchUrl = $url.'?'.http_build_query($all + ['tableSearch' => 'Эпиграфика']);
        $this->get($searchUrl)->assertOk()
            ->assertDontSeeText($document->title)
            ->assertSeeText('Подходящих файлов не найдено')
            ->assertDontSeeText('Библиотека пуста');
    }
}
