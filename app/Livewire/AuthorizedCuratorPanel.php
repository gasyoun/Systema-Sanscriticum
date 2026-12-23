<?php

declare(strict_types=1);

namespace App\Livewire;

use Awcodes\Curator\Components\Modals\CuratorPanel;
use Awcodes\Curator\Models\Media;

/**
 * Панель выбора Curator — отдельный Livewire-компонент, не страница ресурса.
 * Поиск и getFiles читают медиатеку без политики, а /livewire/update не
 * повторяет middleware панели.
 */
class AuthorizedCuratorPanel extends CuratorPanel
{
    public function boot(): void
    {
        abort_unless(auth()->user()?->can('viewAny', Media::class) === true, 403);
    }
}
