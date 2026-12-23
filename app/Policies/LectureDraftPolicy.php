<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\LectureDraft;
use App\Models\User;

/**
 * Черновики лекций. Без политики Filament пускает любой Livewire-mount:
 * гость видел чужие названия, студент создавал черновик.
 * Админ видит все записи, редактор — только свои. Как LectureDraftController.
 */
class LectureDraftPolicy
{
    public function viewAny(?User $user): bool
    {
        return $this->isEditor($user);
    }

    public function view(?User $user, LectureDraft $draft): bool
    {
        return $this->canTouch($user, $draft);
    }

    public function create(?User $user): bool
    {
        return $this->isEditor($user);
    }

    public function update(?User $user, LectureDraft $draft): bool
    {
        return $this->canTouch($user, $draft);
    }

    public function delete(?User $user, LectureDraft $draft): bool
    {
        return $this->canTouch($user, $draft);
    }

    public function deleteAny(?User $user): bool
    {
        return $this->isEditor($user);
    }

    public function forceDelete(?User $user, LectureDraft $draft): bool
    {
        return $this->canTouch($user, $draft);
    }

    public function forceDeleteAny(?User $user): bool
    {
        return $this->isEditor($user);
    }

    public function restore(?User $user, LectureDraft $draft): bool
    {
        return $this->canTouch($user, $draft);
    }

    public function restoreAny(?User $user): bool
    {
        return $this->isEditor($user);
    }

    public function replicate(?User $user, LectureDraft $draft): bool
    {
        return $this->canTouch($user, $draft);
    }

    public function reorder(?User $user): bool
    {
        return $this->isAdmin($user);
    }

    public function seesAll(?User $user): bool
    {
        return $this->isAdmin($user);
    }

    private function canTouch(?User $user, LectureDraft $draft): bool
    {
        if (! $this->isEditor($user) || $user === null) {
            return false;
        }

        if ($this->isAdmin($user)) {
            return true;
        }

        return (int) $draft->created_by === (int) $user->id;
    }

    private function isEditor(?User $user): bool
    {
        return $user instanceof User
            && ($this->isAdmin($user) || (bool) $user->is_lecture_editor);
    }

    private function isAdmin(?User $user): bool
    {
        return $user instanceof User
            && ($user->isAdminLike() || (bool) $user->is_admin);
    }
}
