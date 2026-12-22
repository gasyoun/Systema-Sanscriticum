<?php

declare(strict_types=1);

namespace App\Services\Membership;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Access\BuhlerChapterWindow;
use App\Services\Access\BuhlerCohortReleaseStateReader;
use App\Services\Access\BuhlerFullSettlementProof;
use App\Support\BuhlerLessonPages;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use League\Flysystem\WhitespacePathNormalizer;

final class BuhlerPupilSupplements
{
    public const LESSON_ID = 2200;

    // The initial release markers authorize this named course/cohort/edition only.
    // A later grant requires an independently approved scope, not merely another
    // group's progression row or an identically named course.
    private const COURSE_ID = 343;

    private const GROUP_ID = 81;

    private const EDITION = 'buhler-ru-1923';

    public const FILENAME = 'buhler-xxxi-paid-shiksha-supplement.pdf';

    public const PATH = 'paid-supplements/buhler-xxxi/'.self::FILENAME;

    public const READY = 'paid-supplements/buhler-xxxi/ready-v1';

    public const SECOND_FILENAME = 'buhler-xxxii-paid-shiksha-supplement.pdf';

    public const SECOND_PATH = 'paid-supplements/buhler-xxxii/'.self::SECOND_FILENAME;

    public const SECOND_READY = 'paid-supplements/buhler-xxxii/ready-v1';

    private const DOCS = [
        31 => [self::PATH, self::READY, self::FILENAME],
        32 => [self::SECOND_PATH, self::SECOND_READY, self::SECOND_FILENAME],
    ];

    private const SIGNATURES = [
        31 => [56919, 'b40f5ceff150e977ad40f31c55751fdd8d2ecc8896940dbd825bdb9b7486f08f'],
        32 => [57749, '90d4abc53d14274aaa055d83945ec14ed76188bf48ac7e76405b69868805b11e'],
    ];

    public function __construct(
        private readonly PaidShikshaEligibility $shiksha,
        private readonly BuhlerCohortReleaseStateReader $cohorts,
        private readonly BuhlerFullSettlementProof $settlement,
        private readonly array $signatures = self::SIGNATURES,
        // No commercial agreement version has yet been verified for this scope.
        // A future reviewed mapping may set it; neither an environment string
        // nor an HTTP argument can turn whole-course access on.
        private readonly ?string $commercialPackageVersion = null,
    ) {}

    /** Reserved managed paths never belong to generic attachments, transcripts or ZIPs. */
    public static function isReservedStoredPath(string $path): bool
    {
        try {
            $normalized = (new WhitespacePathNormalizer)->normalizePath($path);
        } catch (FilesystemException) {
            return true;
        }

        return str_starts_with($normalized, 'paid-supplements/')
            || str_starts_with($normalized, 'private-cabinet-staging/')
            || in_array(basename($normalized), [self::FILENAME, self::SECOND_FILENAME], true);
    }

    /** @return array<int, string> chapter => existing authenticated cabinet URL */
    public function cardsFor(?User $user): array
    {
        $out = [];
        foreach ($this->releasesFor($user, [31, 32]) as $number => $_release) {
            $out[$number] = $number === 31
                ? route('student.lesson.material', [BuhlerLessonPages::COURSE_SLUG, self::LESSON_ID, self::FILENAME])
                : route('student.buhler.pupil-supplement', ['chapter' => $number]);
        }

        return $out;
    }

    /** @return array{filename:string,bytes:string}|null */
    public function downloadFor(?User $user, int $chapter): ?array
    {
        return $this->releasesFor($user, [$chapter])[$chapter] ?? null;
    }

    /**
     * Only reviewed static conditions PDFs. No lesson body, teacher key, tree,
     * combined hint bank, generated slug or arbitrary path is accepted.
     *
     * @return array<int, array{filename:string,bytes:string}>
     */
    private function releasesFor(?User $user, array $chapters): array
    {
        if (config('buhler_pupil_supplements.runtime_enabled', false) !== true || ! $user instanceof User) {
            return [];
        }

        $ready = [];
        foreach ($chapters as $chapter) {
            if (! isset(self::DOCS[$chapter], $this->signatures[$chapter])) {
                continue;
            }
            [, $marker] = self::DOCS[$chapter];
            [, $hash] = $this->signatures[$chapter];
            if (in_array($this->readBounded($marker, 65), [$hash, $hash."\n"], true)) {
                $ready[] = $chapter;
            }
        }
        if ($ready === []) {
            return [];
        }

        $course = Course::query()->whereKey(self::COURSE_ID)->where('slug', BuhlerLessonPages::COURSE_SLUG)->where('is_active', true)->first();
        if (! $course instanceof Course || ! $this->shiksha->confirms($user)) {
            return [];
        }
        $state = $this->cohorts->forStudent($user, $course);
        if ($state === null || (int) $state->course_id !== self::COURSE_ID || (int) $state->group_id !== self::GROUP_ID || $state->edition_key !== self::EDITION) {
            return [];
        }
        // An edition is not a commercial contract. The proof reader must return
        // false unless a matching whole-course settlement is independently verified.
        $full = $this->settlement->confirms((int) $user->id, (int) $course->id, (int) $state->group_id, $state->edition_key, $this->commercialPackageVersion);
        $out = [];
        foreach ($ready as $chapter) {
            if (! BuhlerChapterWindow::allows($chapter, $state->last_completed_chapter, true, true, $full, BuhlerChapterWindow::SHIKSHA_SUPPLEMENT, true)) {
                continue;
            }
            if ($chapter === 31 && ! Lesson::query()->whereKey(self::LESSON_ID)
                ->where('course_id', $course->id)->where('title', 'Урок XXXI — Имена числительные')
                ->where('is_published', true)->exists()) {
                continue;
            }
            [$path, , $filename] = self::DOCS[$chapter];
            [$size, $hash] = $this->signatures[$chapter];
            $bytes = $this->readBounded($path, $size);
            if (is_string($bytes) && strlen($bytes) === $size && hash('sha256', $bytes) === $hash) {
                $out[$chapter] = ['filename' => $filename, 'bytes' => $bytes];
            }
        }

        return $out;
    }

    private function readBounded(string $path, int $max): ?string
    {
        // The preparer writes regular single-link files owned by the serving
        // process with mode 0600, under private 0700 directories. Validate the
        // opened handle as well as its path. A deployment mismatch is a refusal.
        if (! function_exists('posix_geteuid') || config('filesystems.disks.local.driver') !== 'local'
            || config('filesystems.disks.public.driver') !== 'local'
            || config('filesystems.disks.local.serve', false) !== false
            || config('filesystems.disks.local.visibility', 'private') !== 'private') {
            return null;
        }
        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));
        if (! is_string($root)) {
            return null;
        }
        $uid = posix_geteuid();
        $stat = @lstat($root);
        if ($stat === false || ! in_array($stat['uid'], [0, $uid], true) || ($stat['mode'] & 0170022) !== 0040000) {
            return null;
        }
        $filename = $root.'/'.$path;
        clearstatcache(true, $filename);
        if (realpath($filename) !== $filename) {
            return null;
        }
        foreach ([public_path(), Storage::disk('public')->path('')] as $public) {
            $publicRoot = realpath($public) ?: rtrim($public, '/');
            if ($filename === $publicRoot || str_starts_with($filename, $publicRoot.'/')) {
                return null;
            }
        }
        foreach ([dirname(dirname($filename)), dirname($filename)] as $dir) {
            clearstatcache(true, $dir);
            $stat = @lstat($dir);
            if ($stat === false || $stat['uid'] !== $uid || ($stat['mode'] & 0177777) !== 0040700) {
                return null;
            }
        }
        $entry = @lstat($filename);
        $isPrivate = static fn (array|false $info): bool => $info !== false && $info['uid'] === $uid
            && ($info['mode'] & 0177777) === 0100600 && $info['nlink'] === 1 && $info['size'] <= $max;
        if (! $isPrivate($entry)) {
            return null;
        }
        $stream = @fopen($filename, 'rb');
        if (! is_resource($stream)) {
            return null;
        }
        try {
            $opened = fstat($stream);
            if (! $isPrivate($opened) || $entry['dev'] !== $opened['dev'] || $entry['ino'] !== $opened['ino']) {
                return null;
            }
            $bytes = stream_get_contents($stream, $max + 1);

            return is_string($bytes) && strlen($bytes) <= $max ? $bytes : null;
        } finally {
            fclose($stream);
        }
    }
}
