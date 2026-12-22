<?php

declare(strict_types=1);

namespace App\Services\Membership;

use Illuminate\Support\Facades\Storage;

final class BuhlerPrivateStorage
{
    public const DISK = 'buhler-private';

    public const ROOT = '/var/lib/samskrte-buhler';

    // No environment, database or request override. Constructor substitutions
    // exist for dependency-bound, unprivileged test fixtures only.
    public function __construct(
        private readonly string $approvedRoot = self::ROOT,
        private readonly string $trustedAncestor = '/',
        private readonly int $ancestorUid = 0,
    ) {}

    public function root(): ?string
    {
        $disk = config('filesystems.disks.'.self::DISK);
        if (! function_exists('posix_geteuid') || ! is_array($disk)
            || ($disk['driver'] ?? null) !== 'local' || ($disk['root'] ?? null) !== $this->approvedRoot
            || ($disk['serve'] ?? null) !== false || ($disk['visibility'] ?? null) !== 'private'
            || ($disk['directory_visibility'] ?? null) !== 'private'
            || ($disk['permissions']['file']['private'] ?? null) !== 0600
            || ($disk['permissions']['dir']['private'] ?? null) !== 0700
            || isset($disk['url']) || config('filesystems.disks.public.driver') !== 'local') {
            return null;
        }

        clearstatcache(true);
        $root = $this->approvedRoot;
        if (realpath($root) !== $root || $root === $this->trustedAncestor) {
            return null;
        }
        $s = @lstat($root);
        if ($s === false || ($s['mode'] & 0177777) !== 0040700 || $s['uid'] !== posix_geteuid()) {
            return null;
        }
        for ($dir = dirname($root); ; $dir = dirname($dir)) {
            $s = @lstat($dir);
            if ($s === false || ($s['mode'] & 0170022) !== 0040000 || $s['uid'] !== $this->ancestorUid) {
                return null;
            }
            if ($dir === $this->trustedAncestor) {
                break;
            }
            if ($dir === dirname($dir)) {
                return null;
            }
        }
        $overlap = static function (string $other) use ($root): bool {
            $other = rtrim(realpath($other) ?: $other, '/');

            return $other === $root || str_starts_with($root, $other.'/') || str_starts_with($other, $root.'/');
        };
        // Reject both a published tree and a configured web symlink into this tree.
        foreach ([public_path(), (string) config('filesystems.disks.public.root'), (string) config('filesystems.disks.local.root'), ...array_values(config('filesystems.links', []))] as $exposed) {
            if (! is_string($exposed) || $exposed === '' || $overlap($exposed)) {
                return null;
            }
        }

        // Never ask Flysystem to initialize a missing directory.
        return rtrim(Storage::disk(self::DISK)->path(''), '/') === $root ? $root : null;
    }
}
