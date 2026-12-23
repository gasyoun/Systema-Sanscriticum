<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\AdminDocumentResource\Pages\CreateAdminDocument;
use App\Filament\Resources\AdminDocumentResource\Pages\EditAdminDocument;
use App\Models\AdminDocument;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

final class AdminDocumentDerivedKindEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_clearing_the_document_kind_redetects_it_and_keeps_the_edited_note(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);
        $url = 'https://example.test/fixture-guide.pdf#page=3';

        Livewire::test(CreateAdminDocument::class)
            ->fillForm([
                'title' => 'Учебное пособие (фикстура)',
                'description' => 'Первое примечание',
                'source_url' => $url,
                'category' => 'teaching',
                'kind' => 'doc',
                'sort_order' => 7,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();
        $document = AdminDocument::query()->where('title', 'Учебное пособие (фикстура)')->sole();

        // A normally saved description must not override a manually chosen kind.
        Livewire::test(EditAdminDocument::class, ['record' => $document->getRouteKey()])
            ->assertFormSet(['kind' => 'doc', 'description' => 'Первое примечание'])
            ->fillForm(['description' => 'Уточнённое примечание'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('doc', $document->fresh()->kind);

        // Choose the field's “Определить по ссылке” placeholder and save
        // a new note without changing the existing URL.
        Livewire::test(EditAdminDocument::class, ['record' => $document->getRouteKey()])
            ->assertFormSet(['kind' => 'doc', 'description' => 'Уточнённое примечание'])
            ->fillForm(['kind' => null, 'description' => 'Исправленное примечание о пособии'])
            ->call('save')
            ->assertHasNoFormErrors();

        $saved = $document->fresh();
        $this->assertSame('pdf', $saved->kind);
        $this->assertSame('Исправленное примечание о пособии', $saved->description);
        $this->assertSame($url, $saved->source_url);
        $this->assertSame('example.test', $saved->host);
        $this->assertSame('teaching', $saved->category);
        $this->assertSame(7, $saved->sort_order);
        $this->assertSame($admin->id, $saved->added_by_user_id);
        $this->assertTrue($saved->is_active);

        Livewire::test(EditAdminDocument::class, ['record' => $saved->getRouteKey()])
            ->assertFormSet([
                'kind' => 'pdf',
                'description' => 'Исправленное примечание о пособии',
                'source_url' => $url,
            ])
            ->fillForm(['source_url' => null, 'description' => 'Неполная правка'])
            ->call('save')
            ->assertHasFormErrors(['source_url' => 'required']);
        $this->assertSame($url, $document->fresh()->source_url);
        $this->assertSame('Исправленное примечание о пособии', $document->fresh()->description);
    }
}
