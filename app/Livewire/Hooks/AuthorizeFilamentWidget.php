<?php

declare(strict_types=1);

namespace App\Livewire\Hooks;

use Filament\Widgets\Widget;
use Livewire\ComponentHook;

/**
 * Filament widgets call canView() only from hydrateCanAuthorizeAccess().
 * The first Livewire mount skips hydrate, so a direct component request
 * renders the widget even when canView() is false.
 */
class AuthorizeFilamentWidget extends ComponentHook
{
    public function mount(mixed $params = null, mixed $parent = null): void
    {
        $this->authorizeWidget();
    }

    public function hydrate(mixed $memo = null): void
    {
        $this->authorizeWidget();
    }

    private function authorizeWidget(): void
    {
        if (! $this->component instanceof Widget) {
            return;
        }

        abort_unless($this->component::canView(), 403);
    }
}
