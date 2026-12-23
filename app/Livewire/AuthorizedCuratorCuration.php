<?php

declare(strict_types=1);

namespace App\Livewire;

use Awcodes\Curator\Components\Modals\CuratorCuration;

/**
 * Кроп Curator рендерит имя и URL медиа без политики. Сохранение уже
 * спрашивает update, а первый mount идёт через /livewire/update без
 * middleware панели.
 */
class AuthorizedCuratorCuration extends CuratorCuration
{
    public function boot(): void
    {
        abort_unless(auth()->user()?->can('view', $this->media) === true, 403);
    }
}
