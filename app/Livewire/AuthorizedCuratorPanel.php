<?php

declare(strict_types=1);

namespace App\Livewire;

use Awcodes\Curator\Components\Modals\CuratorPanel;
use Awcodes\Curator\Models\Media;
use Illuminate\Contracts\View\View;

/**
 * Панель выбора Curator — отдельный Livewire-компонент, не страница ресурса.
 * Поиск и getFiles читают медиатеку без политики, а /livewire/update не
 * повторяет middleware панели.
 *
 * Curator вставляет эту панель в конец каждой страницы админки, включая вход.
 * Отказ здесь не должен закрывать саму страницу: прямой запрос компонента
 * получает 403, а встроенный рендер для гостя и преподавателя просто пустой.
 */
class AuthorizedCuratorPanel extends CuratorPanel
{
    public function boot(): void
    {
        $this->guardLibraryAccess();
    }

    public function render(): View
    {
        $this->guardLibraryAccess();

        if (! $this->viewerMayUseLibrary()) {
            return view('livewire.authorized-curator-denied');
        }

        return parent::render();
    }

    public function getFiles(int $page = 0, bool $excludeSelected = false): array
    {
        abort_unless($this->viewerMayUseLibrary(), 403);

        return parent::getFiles($page, $excludeSelected);
    }

    private function guardLibraryAccess(): void
    {
        if ($this->viewerMayUseLibrary()) {
            return;
        }

        if ($this->isDirectComponentRequest()) {
            abort(403);
        }

        $this->skipRender();
    }

    private function viewerMayUseLibrary(): bool
    {
        return auth()->user()?->can('viewAny', Media::class) === true;
    }

    private function isDirectComponentRequest(): bool
    {
        $path = request()->path();

        return str_starts_with($path, 'livewire/')
            || str_starts_with($path, 'livewire-unit-test-endpoint/');
    }
}
