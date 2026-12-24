<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Membership\BuhlerPrivateStorage;
use Illuminate\Support\Facades\Storage;

trait UsesBuhlerPrivateDisk
{
    private function fakeBuhlerPrivateDisk(): void
    {
        $disk = Storage::fake(BuhlerPrivateStorage::DISK, ['visibility' => 'private', 'directory_visibility' => 'private']);
        $root = rtrim($disk->path(''), '/');
        chmod($root, 0700);
        config()->set('filesystems.disks.'.BuhlerPrivateStorage::DISK.'.root', $root);
        $this->app->instance(BuhlerPrivateStorage::class, new BuhlerPrivateStorage($root, dirname($root), posix_geteuid()));
    }
}
