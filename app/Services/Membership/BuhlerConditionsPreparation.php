<?php

declare(strict_types=1);

namespace App\Services\Membership;

use App\Models\Course;
use App\Models\Lesson;
use App\Support\BuhlerLessonPages;
use App\Support\Impersonation;
use App\Support\RoleGate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

class BuhlerConditionsPreparation
{
    public const COURSE_ID = 343;

    public const GROUP_ID = 81;

    public const LESSON_ID = 2200;

    public const STAGING_ROOT = 'private-cabinet-staging';

    private const SERVED_ROOT = 'paid-supplements';

    private const READY = 'ready-v1';

    private const LOCK = '.promotion-v1.lock';

    public const DOCS = [
        'xxxi' => [
            'directory' => 'buhler-xxxi',
            'file' => 'buhler-xxxi-paid-shiksha-supplement.pdf',
            'bytes' => 56919,
            'sha256' => 'b40f5ceff150e977ad40f31c55751fdd8d2ecc8896940dbd825bdb9b7486f08f',
        ],
        'xxxii' => [
            'directory' => 'buhler-xxxii',
            'file' => 'buhler-xxxii-paid-shiksha-supplement.pdf',
            'bytes' => 57749,
            'sha256' => '90d4abc53d14274aaa055d83945ec14ed76188bf48ac7e76405b69868805b11e',
        ],
    ];

    public static function enabled(string $supplement): bool
    {
        return isset(self::DOCS[$supplement]) && config("buhler_conditions_admin.{$supplement}_prepare", false) === true;
    }

    public static function assertCanonicalContext(string $supplement): void
    {
        abort_unless(isset(self::DOCS[$supplement]), 403);
        $course = Course::query()->whereKey(self::COURSE_ID)
            ->where('slug', BuhlerLessonPages::COURSE_SLUG)
            ->where('is_active', true)
            ->whereHas('groups', fn (Builder $query) => $query->whereKey(self::GROUP_ID))
            ->first();
        abort_unless($course instanceof Course, 409);

        if ($supplement === 'xxxi') {
            $ids = Lesson::query()->where('course_id', $course->id)
                ->where('title', 'Урок XXXI — Имена числительные')
                ->where('is_published', true)->limit(2)->pluck('id');
            abort_unless($ids->count() === 1 && (int) $ids->first() === self::LESSON_ID, 409);
        }
    }

    public function prepare(string $supplement): void
    {
        abort_unless(self::enabled($supplement) && RoleGate::isSuperAdmin() && ! Impersonation::isActive(), 403);
        self::assertCanonicalContext($supplement);

        $doc = self::DOCS[$supplement];
        $root = $this->privateLocalRoot();
        $staging = $root.'/'.self::STAGING_ROOT.'/'.$doc['directory'];
        foreach ([dirname($staging), $staging] as $directory) {
            abort_unless($this->privateDirectory($directory), 409);
        }
        $source = $staging.'/conditions.pdf';
        $sha256 = $this->expectedSha256($supplement);
        $contents = $this->readVerified($source, $doc['bytes'], $sha256);

        $served = $root.'/'.self::SERVED_ROOT.'/'.$doc['directory'];
        foreach ([dirname($served), $served] as $directory) {
            if ($this->stat($directory) === false) {
                abort_unless(@mkdir($directory, 0700) || $this->privateDirectory($directory), 503);
            }
            abort_unless($this->privateDirectory($directory), 409);
        }

        $ready = $served.'/'.self::READY;
        abort_if($this->stat($ready) !== false, 409);
        $lockPath = $served.'/'.self::LOCK;
        $lock = $this->openPrivateLock($lockPath);
        try {
            abort_unless(flock($lock, LOCK_EX | LOCK_NB), 409);
            abort_unless($this->samePrivateFile($lockPath, $lock), 409);
            abort_if($this->stat($ready) !== false, 409);
            self::assertCanonicalContext($supplement);
            abort_unless($this->readVerified($source, $doc['bytes'], $sha256) === $contents, 409);

            $target = $served.'/'.$doc['file'];
            if ($this->stat($target) === false) {
                $this->installWithoutReplace($served, $target, $ready, $contents, $doc['bytes'], $sha256);
            }
            $this->readVerified($target, $doc['bytes'], $sha256);
            abort_if($this->stat($ready) !== false, 409);
        } finally {
            fclose($lock);
        }
    }

    protected function expectedSha256(string $supplement): string
    {
        return self::DOCS[$supplement]['sha256'];
    }

    private function privateLocalRoot(): string
    {
        abort_unless(function_exists('posix_geteuid')
            && config('filesystems.disks.local.driver') === 'local'
            && config('filesystems.disks.public.driver') === 'local'
            && config('filesystems.disks.local.visibility', 'private') === 'private'
            && config('filesystems.disks.local.serve', false) === false, 503);
        $root = realpath(Storage::disk('local')->path(''));
        $web = realpath(public_path());
        $public = realpath(Storage::disk('public')->path('')) ?: Storage::disk('public')->path('');
        abort_unless(is_string($root) && is_string($web), 503);
        $stat = $this->stat($root);
        abort_unless($stat !== false && ($stat['mode'] & 0170022) === 0040000
            && in_array($stat['uid'], [0, posix_geteuid()], true), 503);

        foreach ([self::STAGING_ROOT, self::SERVED_ROOT] as $relative) {
            $private = $root.'/'.$relative.'/';
            foreach ([$web, $public] as $publicPath) {
                $publicPath = rtrim($publicPath, '/').'/';
                abort_if(str_starts_with($private, $publicPath) || str_starts_with($publicPath, $private), 503);
            }
        }

        return $root;
    }

    /** @return resource */
    private function openPrivateLock(string $path)
    {
        if ($this->stat($path) === false) {
            $directory = dirname($path);
            $candidate = tempnam($directory, '.prepare-lock-');
            abort_unless(is_string($candidate), 503);
            try {
                abort_unless(dirname($candidate) === $directory && $this->privateFile($this->stat($candidate)), 503);
                // Install an already-private lock file, without changing any
                // existing lock's owner, mode or content.
                abort_unless(@link($candidate, $path) || $this->stat($path) !== false, 503);
            } finally {
                @unlink($candidate);
            }
        }

        abort_unless($this->privateFile($this->stat($path)), 409);
        $handle = @fopen($path, 'r+b');
        abort_unless(is_resource($handle), 503);
        if (! $this->samePrivateFile($path, $handle)) {
            fclose($handle);
            abort(409);
        }

        return $handle;
    }

    private function readVerified(string $path, int $bytes, string $digest): string
    {
        abort_unless($this->privateFile($this->stat($path)), 409);
        $stream = @fopen($path, 'rb');
        abort_unless(is_resource($stream), 409);
        try {
            abort_unless($this->samePrivateFile($path, $stream), 409);
            $contents = stream_get_contents($stream, $bytes + 1);
            abort_unless($this->samePrivateFile($path, $stream), 409);
        } finally {
            fclose($stream);
        }
        abort_unless(is_string($contents) && strlen($contents) === $bytes
            && (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents) === 'application/pdf'
            && hash_equals($digest, hash('sha256', $contents)), 409);

        return $contents;
    }

    private function installWithoutReplace(
        string $dir,
        string $target,
        string $ready,
        string $contents,
        int $bytes,
        string $digest,
    ): void {
        $candidate = tempnam($dir, '.prepare-');
        abort_unless(is_string($candidate), 503);
        try {
            abort_unless(dirname($candidate) === $dir && $this->privateFile($this->stat($candidate)), 503);
            $stream = @fopen($candidate, 'r+b');
            abort_unless(is_resource($stream), 503);
            try {
                abort_unless($this->samePrivateFile($candidate, $stream)
                    && fwrite($stream, $contents) === $bytes && fflush($stream) && fsync($stream), 503);
            } finally {
                fclose($stream);
            }
            $this->readVerified($candidate, $bytes, $digest);
            abort_if($this->stat($ready) !== false, 409);
            abort_unless(@link($candidate, $target), 409);
        } finally {
            @unlink($candidate);
        }
    }

    private function stat(string $path): array|false
    {
        clearstatcache(true, $path);

        return @lstat($path);
    }

    private function privateDirectory(string $path): bool
    {
        $stat = $this->stat($path);

        return $stat !== false && $stat['uid'] === posix_geteuid() && ($stat['mode'] & 0177777) === 0040700;
    }

    private function privateFile(array|false $stat): bool
    {
        return $stat !== false && $stat['uid'] === posix_geteuid() && ($stat['mode'] & 0177777) === 0100600 && $stat['nlink'] === 1;
    }

    /** @param  resource  $handle */
    private function samePrivateFile(string $path, $handle): bool
    {
        $entry = $this->stat($path);
        $fd = fstat($handle);

        return $this->privateFile($entry) && $this->privateFile($fd)
            && $entry['dev'] === $fd['dev'] && $entry['ino'] === $fd['ino'];
    }
}
