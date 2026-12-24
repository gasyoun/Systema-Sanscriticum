<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\AdminDocumentResource;
use App\Filament\Resources\AdminDocumentResource\Pages\ListAdminDocuments;
use App\Models\AdminDocument;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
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

    public function test_list_fetches_only_the_document_author_name_and_id(): void
    {
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        $author = User::factory()->create(['name' => 'Учебный автор документа']);
        $document = AdminDocument::query()->create([
            'title' => 'Учебный документ с автором',
            'source_url' => 'https://example.test/fixture-with-author.pdf',
            'added_by_user_id' => $author->id,
        ]);
        $unattributed = AdminDocument::query()->create([
            'title' => 'Учебный документ без автора',
            'source_url' => 'https://example.test/fixture-without-author.pdf',
        ]);

        DB::enableQueryLog();
        try {
            $this->get(AdminDocumentResource::getUrl('index'))->assertOk()
                ->assertSeeText($document->title)
                ->assertSeeText($unattributed->title);
            Filament::setCurrentPanel(Filament::getPanel('admin'));
            $component = Livewire::test(ListAdminDocuments::class)
                ->set('toggledTableColumns.addedBy.name', true)
                ->assertSeeText($author->name)
                ->assertCanSeeTableRecords([$document, $unattributed]);
            $records = $component->instance()->getTableRecords();
            $related = $records->firstWhere('id', $document->id)->addedBy;
            $this->assertSame($author->name, $related->name);
            $this->assertNull($records->firstWhere('id', $unattributed->id)->addedBy);
            $this->assertEqualsCanonicalizing(['id', 'name'], array_keys($related->getAttributes()));
            $queries = collect(DB::getQueryLog())->pluck('query')
                ->map(fn (string $sql): string => str_replace(['"', '`'], '', $sql))
                ->filter(fn (string $sql): bool => str_contains($sql, 'from users') && str_contains($sql, 'users.id in'));
            $this->assertNotEmpty($queries);
            $this->assertTrue($queries->every(fn (string $sql): bool => str_starts_with($sql, 'select id, name')));
        } finally {
            DB::disableQueryLog();
        }
    }
}
