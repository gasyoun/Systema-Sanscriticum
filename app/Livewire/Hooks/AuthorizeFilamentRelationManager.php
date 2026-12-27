<?php

declare(strict_types=1);

namespace App\Livewire\Hooks;

use Filament\Resources\Pages\Page;
use Filament\Resources\RelationManagers\RelationManager;
use Illuminate\Database\Eloquent\Model;
use Livewire\ComponentHook;

/**
 * Filament relation managers call canViewForRecord() only from hydrate.
 * The first Livewire mount skips hydrate. That check also authorizes the
 * related model, and a missing policy allows the request. A student or guest
 * could therefore read another student's payments from the user card.
 */
class AuthorizeFilamentRelationManager extends ComponentHook
{
    public function mount(mixed $params = null, mixed $parent = null): void
    {
        $this->authorizeRelationManager();
    }

    public function hydrate(mixed $memo = null): void
    {
        $this->authorizeRelationManager();
    }

    private function authorizeRelationManager(): void
    {
        if (! $this->component instanceof RelationManager) {
            return;
        }

        $pageClass = $this->component->pageClass;
        $owner = $this->component->getOwnerRecord();

        abort_unless(
            is_string($pageClass)
            && is_a($pageClass, Page::class, true)
            && $owner instanceof Model,
            403,
        );

        $resource = $pageClass::getResource();

        abort_unless(
            $resource::canViewAny()
            && $resource::canView($owner)
            && $this->component::canViewForRecord($owner, $pageClass),
            403,
        );
    }
}
