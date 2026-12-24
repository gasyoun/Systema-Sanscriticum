<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Group;
use App\Support\BuhlerLessonPages;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class AuditBuhlerManagedMaterialInventory extends Command
{
    protected $signature = 'buhler:audit-material-inventory
        {--read-only : Explicitly authorize an aggregate, metadata-only scan}';

    protected $description = 'Count course 343 / group 81 material metadata without fetching assets or personal data';

    private const COURSE = 343;

    private const GROUP = 81;

    private const GROUP_SLUG = 'grammatika-po-biulleru-gr27';

    /** @var array<int, array{int, int}> Exact, already verified HTML lesson records. */
    private const CHAPTER_REFS = [2199 => [0, 30], 2200 => [1, 31]];

    public function handle(): int
    {
        if (! $this->option('read-only')) {
            $this->error('No scan performed. An authorized operator must explicitly pass --read-only.');

            return self::FAILURE;
        }

        try {
            if (! $this->scopeIsCurrent()) {
                $this->error('Inventory HOLD: canonical course and active group relation not verified.');

                return self::FAILURE;
            }

            $roots = $this->localRoots();
            if ($roots === null) {
                $this->error('Inventory HOLD: writable or remote storage is not required; local roots could not be verified.');

                return self::FAILURE;
            }

            $this->line(json_encode($this->inventory($roots), JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            // Exception details can contain SQL, filesystem paths, URLs or metadata.
            $this->error('Inventory HOLD: metadata check could not complete. No assets were fetched or changed.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function scopeIsCurrent(): bool
    {
        return DB::table('courses')->where('id', self::COURSE)
            ->where('slug', BuhlerLessonPages::COURSE_SLUG)->where('is_active', true)->exists()
            && DB::table('course_group')->where('course_id', self::COURSE)->count() === 1
            && DB::table('course_group')->join('groups', 'groups.id', '=', 'course_group.group_id')
                ->where('course_group.course_id', self::COURSE)->where('groups.id', self::GROUP)
                ->where('groups.slug', self::GROUP_SLUG)->where('groups.status', Group::STATUS_ACTIVE)->exists();
    }

    /** @return array{local: string, public: string}|null */
    private function localRoots(): ?array
    {
        // Resolving a configured Flysystem local adapter can mkdir its root.
        // Check existing absolute directories without instantiating a disk.
        $local = $this->configuredRoot('local');
        $public = $this->configuredRoot('public');
        if ($local === null || $public === null || $local === $public || $this->inside($local, $public)) {
            return null;
        }

        return ['local' => $local, 'public' => $public];
    }

    private function configuredRoot(string $disk): ?string
    {
        $config = config('filesystems.disks.'.$disk);
        if (! is_array($config) || ($config['driver'] ?? null) !== 'local') {
            return null;
        }

        $path = $config['root'] ?? null;
        if (! is_string($path) || str_contains($path, "\0")) {
            return null;
        }

        $absolute = PHP_OS_FAMILY === 'Windows'
            ? ctype_alpha($path[0] ?? '') && ($path[1] ?? '') === ':' && in_array($path[2] ?? '', ['/', '\\'], true)
            : str_starts_with($path, '/');
        if (! $absolute || ! is_dir($path)) {
            return null;
        }

        $real = realpath($path);

        return $real !== false && dirname($real) !== $real ? $real : null;
    }

    private function scopedLessons()
    {
        return DB::table('lessons')->where('course_id', self::COURSE)
            ->where(fn ($q) => $q->whereNull('group_id')->orWhere('group_id', self::GROUP));
    }

    /** @param array{local: string, public: string} $roots */
    private function inventory(array $roots): array
    {
        $result = [
            'scope' => ['course' => self::COURSE, 'group' => self::GROUP],
            'note' => 'References only; no file bytes or external resources checked. A public/local twin means two paths exist, not equal contents. Legacy audience remains unverified.',
            'lessons' => ['shared' => 0, 'cohort' => 0, 'unpublished' => 0, 'mapped' => 0, 'chapter_unknown' => 0],
            'refs' => [],
            'library' => [
                'course_wide_external' => 0,
                'lesson_linked_external' => 0,
                'chapter_unknown' => 0,
                'audience_unknown' => 0,
            ],
        ];
        $registry = array_column(BuhlerLessonPages::pages(), 'title');
        $mappedIds = [];
        $lessons = $this->scopedLessons()->select([
            'id', 'group_id', 'title', 'is_published', 'attachments', 'homework_attachments', 'transcript_file',
        ])->orderBy('id')->cursor();

        foreach ($lessons as $lesson) {
            $result['lessons'][$lesson->group_id === null ? 'shared' : 'cohort']++;
            $result['lessons']['unpublished'] += (int) ! $lesson->is_published;
            $named = self::CHAPTER_REFS[(int) $lesson->id] ?? null;
            $mapped = $named !== null && $lesson->title === ($registry[$named[0]] ?? null);
            $result['lessons'][$mapped ? 'mapped' : 'chapter_unknown']++;
            if ($mapped) {
                $mappedIds[] = (int) $lesson->id;
            }

            foreach (['material' => 'attachments', 'homework_reference' => 'homework_attachments'] as $kind => $field) {
                foreach ($this->decode($lesson->{$field}) as $entry) {
                    $value = is_array($entry) ? ($entry['path'] ?? $entry['name'] ?? null) : $entry;
                    $this->record($result['refs'], $kind, $value, $mapped, $roots);
                }
            }

            if ((string) $lesson->transcript_file !== '') {
                $this->record($result['refs'], 'transcript', $lesson->transcript_file, $mapped, $roots);
            }
        }

        $library = DB::table('course_materials')->where('course_id', self::COURSE)->where('is_visible', true);
        $result['library']['course_wide_external'] = (clone $library)->whereNull('lesson_id')->count();
        $linked = (clone $library)->whereIn('lesson_id', $this->scopedLessons()->select('id'));
        $result['library']['lesson_linked_external'] = $linked->count();
        $result['library']['chapter_unknown'] = (clone $linked)->whereNotIn('lesson_id', $mappedIds)->count();
        $result['library']['audience_unknown'] = $result['library']['course_wide_external'] + $result['library']['lesson_linked_external'];

        return $result;
    }

    private function decode(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        // Malformed metadata is counted as one unclassifiable asset reference.
        return is_array($decoded) && array_is_list($decoded) ? $decoded : [null];
    }

    private function record(array &$counts, string $kind, mixed $value, bool $mapped, array $roots): void
    {
        $path = is_string($value) ? $value : '';
        $class = match (true) {
            preg_match('~^https?://~i', $path) === 1 => 'external',
            str_starts_with($path, 'lesson-materials/') => 'lesson_materials',
            str_starts_with($path, 'homework-prompts/') => 'homework_prompts',
            str_starts_with($path, 'transcripts/') => 'transcripts',
            default => 'other',
        };
        if ($class === 'external') {
            $state = 'not_checked';
        } elseif (preg_match('~^[^/\x00-\x1F\\\\]+(?:/[^/\x00-\x1F\\\\]+)*$~uD', $path) !== 1
            || preg_match('~(^|/)\.{1,2}(/|$)|:~', $path) === 1) {
            $state = 'invalid_path';
        } else {
            $local = $this->pathState($roots['local'], $path, $roots['public']);
            $public = $this->pathState($roots['public'], $path);
            $state = match (true) {
                $local === 'unsafe' || $public === 'unsafe' => 'unsafe_alias',
                $local === 'file' && $public === 'file' => 'public_local_twin',
                $public === 'file' => 'legacy_public_only',
                $local === 'file' => 'local_only',
                default => 'missing',
            };
        }

        // All legacy path rows lack an explicit media-audience field; preserve HOLD,
        // even when a separate HTML lesson has an exact chapter baseline match.
        $key = implode('.', [$kind, $mapped ? 'chapter_mapped' : 'chapter_unknown', 'audience_unknown', $class, $state]);
        $counts[$key] = ($counts[$key] ?? 0) + 1;
    }

    private function pathState(string $root, string $path, ?string $forbiddenRoot = null): string
    {
        $candidate = $root.DIRECTORY_SEPARATOR.$path;
        $real = realpath($candidate);
        if ($real === false) {
            return is_link($candidate) ? 'unsafe' : 'missing';
        }

        if (! $this->inside($real, $root)
            || ($forbiddenRoot !== null && $this->inside($real, $forbiddenRoot))
            || is_link($candidate) || ! is_file($real)) {
            return 'unsafe';
        }

        return 'file';
    }

    private function inside(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }
}
