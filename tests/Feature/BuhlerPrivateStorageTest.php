<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Membership\BuhlerPrivateStorage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class BuhlerPrivateStorageTest extends TestCase
{
    public function test_production_root_is_fixed_and_misconfiguration_does_not_create_it(): void
    {
        $base = storage_path('framework/testing/missing-buhler-'.bin2hex(random_bytes(8)));
        $this->assertSame('/var/lib/samskrte-buhler', config('filesystems.disks.buhler-private.root'));
        config()->set('filesystems.disks.buhler-private.root', $base);
        $this->assertNull((new BuhlerPrivateStorage)->root());
        $this->assertFalse(file_exists($base));
    }

    public function test_root_ancestry_and_public_visibility_are_independently_required(): void
    {
        $parent = storage_path('framework/testing/buhler-root-'.bin2hex(random_bytes(8)));
        $anchor = $parent.'/system';
        $root = $anchor.'/private';
        mkdir($root, 0700, true);
        try {
            config()->set('filesystems.disks.buhler-private.root', $root);
            Storage::forgetDisk(BuhlerPrivateStorage::DISK);
            $valid = new BuhlerPrivateStorage($root, $parent, posix_geteuid());
            $this->assertSame($root, $valid->root());
            $this->assertNull((new BuhlerPrivateStorage($root, $parent, posix_geteuid() + 1))->root());
            chmod($anchor, 0770);
            $this->assertNull($valid->root());
            chmod($anchor, 0700);
            chmod($root, 0750);
            $this->assertNull($valid->root());
            chmod($root, 0700);
            $alias = $parent.'/alias';
            symlink($anchor, $alias);
            config()->set('filesystems.disks.buhler-private.root', $alias.'/private');
            $this->assertNull((new BuhlerPrivateStorage($alias.'/private', $parent, posix_geteuid()))->root());
            config()->set('filesystems.disks.buhler-private.root', $root);
            config()->set('filesystems.links', [public_path('failed-route') => $root]);
            $this->assertNull($valid->root());
            config()->set('filesystems.links', []);
            config()->set('filesystems.disks.buhler-private.serve', true);
            $this->assertNull($valid->root());
        } finally {
            File::deleteDirectory($parent);
        }
    }
}
