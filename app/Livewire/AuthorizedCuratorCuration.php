<?php

declare(strict_types=1);

namespace App\Livewire;

use Awcodes\Curator\Components\Modals\CuratorCuration;
use Illuminate\Contracts\View\View;

/**
 * Кроп Curator рендерит имя и URL медиа без политики. Сохранение уже
 * спрашивает update, а первый mount идёт через /livewire/update без
 * middleware панели.
 *
 * Если кроп встроен в чужую страницу, отказ не должен ронять эту страницу.
 * Прямой запрос компонента по-прежнему получает 403.
 */
class AuthorizedCuratorCuration extends CuratorCuration
{
    public function boot(): void
    {
        $this->guardMediaAccess();
    }

    public function render(): View
    {
        $this->guardMediaAccess();

        if (! $this->viewerMaySeeMedia()) {
            return view('livewire.authorized-curator-denied');
        }

        return parent::render();
    }

    private function guardMediaAccess(): void
    {
        if ($this->viewerMaySeeMedia()) {
            return;
        }

        if ($this->isDirectComponentRequest()) {
            abort(403);
        }

        $this->skipRender();
    }

    private function viewerMaySeeMedia(): bool
    {
        if (! isset($this->media)) {
            return false;
        }

        return auth()->user()?->can('view', $this->media) === true;
    }

    private function isDirectComponentRequest(): bool
    {
        $path = request()->path();

        return str_starts_with($path, 'livewire/')
            || str_starts_with($path, 'livewire-unit-test-endpoint/');
    }
}
