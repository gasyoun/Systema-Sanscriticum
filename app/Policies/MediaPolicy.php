<?php

namespace App\Policies;

use App\Models\User;
use Awcodes\Curator\Models\Media;

class MediaPolicy
{
    /**
     * Медиатека Curator — сотрудники панели, кроме преподавателя.
     * `/livewire/update` не повторяет middleware панели, поэтому студент
     * и гость сюда не проходят: раньше политика отсекала только преподавателя.
     */
    public function viewAny(User $user): bool
    {
        return $this->canUseLibrary($user);
    }

    public function view(User $user, Media $media): bool
    {
        return $this->canUseLibrary($user);
    }

    public function create(User $user): bool
    {
        return $this->canUseLibrary($user);
    }

    public function update(User $user, Media $media): bool
    {
        return $this->canUseLibrary($user);
    }

    public function delete(User $user, Media $media): bool
    {
        return $this->canUseLibrary($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->canUseLibrary($user);
    }

    public function forceDelete(User $user, Media $media): bool
    {
        return $this->canUseLibrary($user);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->canUseLibrary($user);
    }

    public function restore(User $user, Media $media): bool
    {
        return $this->canUseLibrary($user);
    }

    public function restoreAny(User $user): bool
    {
        return $this->canUseLibrary($user);
    }

    public function replicate(User $user, Media $media): bool
    {
        return $this->canUseLibrary($user);
    }

    public function reorder(User $user): bool
    {
        return $this->canUseLibrary($user);
    }

    private function canUseLibrary(User $user): bool
    {
        if ($user->isTeacher()) {
            return false;
        }

        return $user->isAdminLike()
            || $user->isManager()
            || $user->isAccountant()
            || (bool) $user->is_admin;
    }
}
