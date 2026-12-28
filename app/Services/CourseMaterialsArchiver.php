<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonAccessGrant;
use App\Models\User;
use App\Services\Access\GuestSeatRecordings;
use App\Services\Access\LessonGate;
use App\Services\Membership\BuhlerPupilSupplements;
use App\Services\Membership\PrivateArchiveEligibility;
use App\Services\Membership\RecordingAccessPolicy;
use App\Support\PublicDiskPath;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use PhpZip\Constants\ZipCompressionMethod;
use PhpZip\ZipFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CourseMaterialsArchiver
{
    /**
     * Лимит размера архива — 2 ГБ.
     * Защита от создания гигантских ZIP, которые могут не докачаться.
     */
    private const MAX_ARCHIVE_SIZE_BYTES = 2 * 1024 * 1024 * 1024;

    /**
     * Кеш готового архива на 6 часов.
     */
    private const CACHE_TTL_MINUTES = 360;

    /**
     * Собирает архив материалов курса для конкретного студента.
     */
    public function buildForUser(Course $course, User $user, array $unlockedTariffs): StreamedResponse
    {
        $course->load(['lessons' => function ($q): void {
            $q->orderBy('block_number')->orderBy('id');
        }]);
        $gate = app(LessonGate::class);
        $lessons = $course->lessons->filter(function ($lesson) use ($gate, $user, $course, $unlockedTariffs) {
            if (! $this->isLessonUnlocked($lesson, $unlockedTariffs)) {
                return false;
            }
            $lesson->setRelation('course', $course);

            return $gate->canWatch($user, $lesson);
        });
        $privatePaths = $this->authorizedPrivateMaterialPaths($course, $user, $lessons);

        // Cache scope includes watchable lesson ids and the recording set the
        // gate would open now. Hiding a course can close a preview recording
        // without changing watchable lessons, and a warm ZIP must not keep
        // serving that URL.
        $recordingLessonIds = $this->allowedRecordingLessonIds($user, $course, $lessons);
        $scope = $this->archiveScope($unlockedTariffs, $privatePaths, $lessons, $recordingLessonIds);
        // Never serve a pre-fence cached ZIP; ordinary contents are rebuilt unchanged.
        // v7 drops archives that still listed a hidden preview recording URL.
        // v6 is already the live key after the dotted-path fence.
        $cacheKey = sprintf('course_materials:v7:%d:%s', $course->id, $scope);

        $cachedPath = Cache::get($cacheKey);

        // Если кеш есть и файл на месте — отдаём его
        if ($cachedPath && file_exists($cachedPath)) {
            return $this->respondWithFile($cachedPath, $course);
        }

        // Build only the recording set chosen for this key. A later policy
        // check must not add a URL the key excluded.
        $archivePath = $this->buildArchive($course, $user, $lessons, $unlockedTariffs, $privatePaths, $recordingLessonIds);
        $freshRecordingLessonIds = $this->allowedRecordingLessonIds($user, $course, $lessons);

        if ($freshRecordingLessonIds !== $recordingLessonIds) {
            @unlink($archivePath);
            $recordingLessonIds = $freshRecordingLessonIds;
            $scope = $this->archiveScope($unlockedTariffs, $privatePaths, $lessons, $recordingLessonIds);
            $cacheKey = sprintf('course_materials:v7:%d:%s', $course->id, $scope);
            $archivePath = $this->buildArchive($course, $user, $lessons, $unlockedTariffs, $privatePaths, $recordingLessonIds);
            $stableRecordingLessonIds = $this->allowedRecordingLessonIds($user, $course, $lessons);

            if ($stableRecordingLessonIds !== $recordingLessonIds) {
                @unlink($archivePath);
                $archivePath = $this->buildArchive($course, $user, $lessons, $unlockedTariffs, $privatePaths, $stableRecordingLessonIds);

                return $this->respondWithFile($archivePath, $course);
            }
        }

        Cache::put($cacheKey, $archivePath, now()->addMinutes(self::CACHE_TTL_MINUTES));

        return $this->respondWithFile($archivePath, $course);
    }

    /**
     * @param  Collection<int, Lesson>  $lessons
     * @return list<int>
     */
    private function allowedRecordingLessonIds(User $user, Course $course, Collection $lessons): array
    {
        return $lessons
            ->filter(fn (Lesson $lesson): bool => $this->recordingLinkAllowed($user, $course, $lesson))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $unlockedTariffs
     * @param  array<int, array<string, true>>  $privatePaths
     * @param  Collection<int, Lesson>  $lessons
     * @param  list<int>  $recordingLessonIds
     */
    private function archiveScope(array $unlockedTariffs, array $privatePaths, Collection $lessons, array $recordingLessonIds): string
    {
        return hash('sha256', serialize([
            $this->normalizeTariffs($unlockedTariffs),
            $privatePaths,
            $lessons->pluck('id')->all(),
            $recordingLessonIds,
        ]));
    }

    /**
     * @return array<int, array<string, true>>
     */
    private function authorizedPrivateMaterialPaths(Course $course, User $user, Collection $lessons): array
    {
        $gate = app(LessonGate::class);
        $authorized = [];

        foreach ($lessons as $lesson) {
            $paths = [];
            foreach ((array) $lesson->attachments as $item) {
                $path = $this->canonicalArchivePath($this->attachmentPath($item));
                if ($path !== null && ! BuhlerPupilSupplements::isReservedStoredPath($path) && PublicDiskPath::isPrivateLessonMaterial($path)) {
                    $paths[$path] = true;
                }
            }

            if ($paths === []) {
                continue;
            }

            // Match the existing per-lesson material download decision.
            $lesson->setRelation('course', $course);
            if ($gate->canWatch($user, $lesson)) {
                $authorized[$lesson->id] = $paths;
            }
        }

        return $authorized;
    }

    private function attachmentPath(mixed $item): string
    {
        return is_array($item)
            ? (string) ($item['path'] ?? $item['name'] ?? '')
            : (string) $item;
    }

    /**
     * The public-disk fallback can open any stored relative path. Keep lecture
     * transcripts and student homework files out of the course archive.
     */
    private function archivePathAllowed(string $path): bool
    {
        $path = $this->canonicalArchivePath($path);
        if ($path === null) {
            return false;
        }
        if (str_starts_with($path, 'homework/') || str_starts_with($path, 'transcripts/')) {
            return false;
        }

        return ! BuhlerPupilSupplements::isReservedStoredPath($path);
    }

    /**
     * Stored attachment paths are checked and opened as the same collapsed
     * string. `.` and empty segments are removed before the directory rule,
     * so `./homework/...` cannot pass a prefix check the canonical path fails.
     */
    private function canonicalArchivePath(string $path): ?string
    {
        $path = trim($path);
        if ($path === '' || str_contains($path, '\\') || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return null;
        }
        if (str_starts_with($path, '/') || str_contains($path, '..') || preg_match('#^https?://#i', $path) === 1) {
            return null;
        }

        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                return null;
            }
            $parts[] = $segment;
        }

        return $parts === [] ? null : implode('/', $parts);
    }

    /**
     * Создаёт ZIP-архив через nelexa/zip — корректная UTF-8 поддержка имён.
     *
     * @param  array<int, array<string, true>>  $privatePaths
     */
    /**
     * @param  list<int>  $recordingLessonIds
     */
    private function buildArchive(Course $course, User $user, Collection $accessibleLessons, array $unlockedTariffs, array $privatePaths, array $recordingLessonIds): string
    {
        \Log::info('[Archiver] Старт сборки', [
            'course_id' => $course->id,
            'course_slug' => $course->slug,
            'tariffs' => $unlockedTariffs,
        ]);

        if ($accessibleLessons->isEmpty()) {
            throw new \RuntimeException('У вас нет доступа ни к одному уроку этого курса.');
        }

        $tmpDir = storage_path('app/tmp/course-archives');
        if (! is_dir($tmpDir) && ! mkdir($tmpDir, 0775, true) && ! is_dir($tmpDir)) {
            throw new \RuntimeException('Не удалось создать временную директорию');
        }

        $archivePath = $tmpDir.'/'.$course->slug.'_'.now()->format('Y-m-d_His').'_'.uniqid().'.zip';

        $zipFile = new ZipFile;

        try {
            $totalSize = 0;
            $filesAdded = 0;
            $courseFolder = $this->sanitizeFolderName($course->title);

            foreach ($accessibleLessons->values() as $index => $lesson) {
                if (empty($lesson->attachments) || ! is_array($lesson->attachments)) {
                    continue;
                }

                $lessonNum = str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
                $lessonFolder = $courseFolder.'/Урок '.$lessonNum.' - '.$this->sanitizeFolderName($lesson->title);

                $lessonFiles = [];
                foreach ($lesson->attachments as $item) {
                    $relativePath = $this->canonicalArchivePath($this->attachmentPath($item));
                    if ($relativePath === null || ! $this->archivePathAllowed($relativePath)) {
                        continue;
                    }
                    $absolutePath = isset($privatePaths[$lesson->id][$relativePath])
                        ? PublicDiskPath::absolutePrivateLessonMaterialFile($relativePath)
                        : null;
                    $absolutePath ??= PublicDiskPath::absoluteFile($relativePath);
                    if ($absolutePath === null) {
                        continue;
                    }

                    $fileSize = filesize($absolutePath) ?: 0;

                    if ($totalSize + $fileSize > self::MAX_ARCHIVE_SIZE_BYTES) {
                        $zipFile->close();
                        @unlink($archivePath);
                        throw new \RuntimeException(
                            'Размер архива превысил 2 ГБ. Скачайте материалы поурочно.'
                        );
                    }

                    $lessonFiles[] = ['path' => $absolutePath, 'name' => basename($relativePath)];
                    $totalSize += $fileSize;
                }

                // Reserve genuine filenames, including those that already end in "(2)".
                $originalNames = array_fill_keys(array_column($lessonFiles, 'name'), true);
                foreach ($lessonFiles as $file) {
                    $fileName = $file['name'];
                    $entryName = $this->uniqueMaterialEntryName($zipFile, $lessonFolder, $fileName, $originalNames);

                    $compressionMethod = $this->shouldCompress($fileName)
                        ? ZipCompressionMethod::DEFLATED
                        : ZipCompressionMethod::STORED;

                    $zipFile->addFile($file['path'], $entryName, $compressionMethod);
                    $filesAdded++;
                }
            }

            // The lesson page can open while the recording gate still refuses
            // the embed. The archive must not hand out that raw provider URL.
            $allowedRecordingIds = array_fill_keys($recordingLessonIds, true);
            $videoLessons = $accessibleLessons->filter(
                fn (Lesson $lesson): bool => isset($allowedRecordingIds[(int) $lesson->id])
            );
            $videoLinksContent = $this->buildVideoLinksFile($course, $videoLessons);
            $hasVideoLinks = $videoLinksContent !== null;

            if ($hasVideoLinks) {
                $zipFile->addFromString(
                    $courseFolder.'/Ссылки на видео.txt',
                    $videoLinksContent,
                    ZipCompressionMethod::DEFLATED
                );
            }

            // Падаем только если нет ни файлов, ни ссылок
            if ($filesAdded === 0 && ! $hasVideoLinks) {
                $zipFile->close();
                @unlink($archivePath);
                throw new \RuntimeException('У уроков курса пока нет ни материалов, ни ссылок на видео.');
            }

            $zipFile->saveAsFile($archivePath);
            $zipFile->close();
        } catch (\Throwable $e) {
            $zipFile->close();
            if (file_exists($archivePath)) {
                @unlink($archivePath);
            }
            throw $e;
        }

        \Log::info('[Archiver] Архив собран', [
            'path' => $archivePath,
            'size_bytes' => file_exists($archivePath) ? filesize($archivePath) : 0,
            'files_count' => $filesAdded,
        ]);

        return $archivePath;
    }

    /**
     * Same refusals as RecordingGateController before it redirects to the embed.
     * A hidden non-free preview is the live case: the player returns 404 while
     * the paid student can still open the lesson page and download this archive.
     */
    private function recordingLinkAllowed(User $user, Course $course, Lesson $lesson): bool
    {
        if (! $user->isAdminLike()) {
            if (! $course->is_active) {
                return false;
            }

            if ($lesson->is_preview && ! $lesson->is_free && ! $course->is_visible) {
                return false;
            }
        }

        $closedPrivateOffer = (bool) config('features.membership_private_archives', false)
            && in_array($course->slug, PrivateArchiveEligibility::privateOfferSlugs(), true);
        $public = ((bool) $lesson->is_free || (bool) $lesson->is_preview)
            && (! $closedPrivateOffer || $user->isAdminLike());

        if ($public) {
            return true;
        }

        $hasRecordingGrant = LessonAccessGrant::userCanWatch($user, $lesson)
            || app(GuestSeatRecordings::class)->allows($user, $lesson);

        return app(RecordingAccessPolicy::class)->decide(
            $user,
            $course,
            $lesson,
            $hasRecordingGrant,
            'course_materials_archive',
            false,
        )->allowed;
    }

    /**
     * Собирает текстовый файл со ссылками на видео уроков, сгруппированный по блокам.
     * Возвращает null, если ни одной ссылки нет.
     */
    private function buildVideoLinksFile(Course $course, Collection $lessons): ?string
    {
        /** @var VideoLinkNormalizer $normalizer */
        $normalizer = app(VideoLinkNormalizer::class);

        // Группируем уроки по блокам, сохраняя порядок
        $byBlock = $lessons->groupBy(fn ($l) => (int) ($l->block_number ?? 0))
            ->sortKeys();

        $lines = [];
        $lines[] = 'Курс: '.$course->title;
        $lines[] = 'Сгенерировано: '.now()->format('d.m.Y H:i');
        $lines[] = str_repeat('=', 60);
        $lines[] = '';

        $hasAnyLink = false;

        foreach ($byBlock as $blockNumber => $blockLessons) {
            $blockTitle = $blockNumber > 0
                ? 'Блок '.$blockNumber
                : 'Без блока';

            $lines[] = '### '.$blockTitle.' ###';
            $lines[] = '';

            $lessonIndex = 0;

            foreach ($blockLessons as $lesson) {
                $lessonIndex++;

                // Берём ссылки из всех возможных полей, нормализуем, убираем дубли
                $youtube = $normalizer->youtube($lesson->youtube_url)
                    ?? $normalizer->youtube($lesson->video_url ?? null);

                $rutube = $normalizer->rutube($lesson->rutube_url);

                if ($youtube === null && $rutube === null) {
                    continue;
                }

                $hasAnyLink = true;

                $lines[] = sprintf('Урок %02d: %s', $lessonIndex, $lesson->title);

                if ($youtube !== null) {
                    $lines[] = 'YouTube: '.$youtube;
                }
                if ($rutube !== null) {
                    $lines[] = 'Rutube:  '.$rutube;
                }

                $lines[] = '';
            }

            $lines[] = '';
        }

        if (! $hasAnyLink) {
            return null;
        }

        // BOM для корректного отображения кириллицы в Windows Notepad
        return "\xEF\xBB\xBF".implode("\r\n", $lines);
    }

    /**
     * @param  array<string, true>  $originalNames
     */
    private function uniqueMaterialEntryName(ZipFile $zipFile, string $folder, string $fileName, array $originalNames): string
    {
        $entryName = $folder.'/'.$fileName;
        if (! $zipFile->hasEntry($entryName)) {
            return $entryName;
        }

        $stem = pathinfo($fileName, PATHINFO_FILENAME);
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $extension = $extension === '' ? '' : '.'.$extension;

        $index = 2;
        do {
            $candidate = $stem.' ('.$index.')'.$extension;
            $index++;
            $entryName = $folder.'/'.$candidate;
        } while (isset($originalNames[$candidate]) || $zipFile->hasEntry($entryName));

        return $entryName;
    }

    /**
     * Стоит ли сжимать файл по расширению.
     * Уже сжатые форматы (PDF/MP3/MP4/ZIP/JPG) повторно жать бессмысленно — только время.
     */
    private function shouldCompress(string $fileName): bool
    {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        $alreadyCompressed = [
            'pdf', 'zip', 'rar', '7z', 'gz', 'tar',
            'mp3', 'mp4', 'mov', 'webm', 'm4a', 'aac', 'ogg', 'wav',
            'jpg', 'jpeg', 'png', 'gif', 'webp',
            'docx', 'xlsx', 'pptx', // тоже zip-based
        ];

        return ! in_array($ext, $alreadyCompressed, true);
    }

    /**
     * Доступен ли урок при данном наборе тарифов.
     */
    private function isLessonUnlocked($lesson, array $unlockedTariffs): bool
    {
        return $lesson->isUnlockedBy($unlockedTariffs);
    }

    /**
     * Стабильный список тарифов для хеша кеша.
     */
    private function normalizeTariffs(array $tariffs): array
    {
        $tariffs = array_unique(array_filter($tariffs));
        sort($tariffs);

        return $tariffs;
    }

    /**
     * Чистит имя папки от недопустимых символов.
     * Кириллица сохраняется — nelexa/zip корректно её сериализует с UTF-8.
     */
    private function sanitizeFolderName(string $name): string
    {
        $name = preg_replace('#[\\\\/:*?"<>|]#u', '-', $name);
        $name = preg_replace('/\s+/u', ' ', $name);
        $name = preg_replace('/-{2,}/', '-', $name);

        return trim($name, ' -');
    }

    /**
     * Отдаём готовый ZIP пользователю через стрим.
     * StreamedResponse лучше readfile()/file_get_contents() для больших файлов —
     * не буферизует контент в PHP-памяти.
     */
    private function respondWithFile(string $path, Course $course): StreamedResponse
    {

        \Log::info('[Archiver] Отдаём файл', [
            'path' => $path,
            'exists' => file_exists($path),
            'size' => file_exists($path) ? filesize($path) : 0,
        ]);

        $downloadName = sprintf(
            'materials_%s_%s.zip',
            $course->slug,
            now()->format('Y-m-d')
        );

        $fileSize = filesize($path);

        return response()->stream(function () use ($path): void {
            if (ob_get_level()) {
                ob_end_clean();
            }

            $handle = fopen($path, 'rb');
            if ($handle === false) {
                return;
            }

            while (! feof($handle)) {
                echo fread($handle, 1024 * 1024); // 1 МБ за раз
                flush();
            }

            fclose($handle);
        }, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.$downloadName.'"',
            'Content-Length' => (string) $fileSize,
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Accel-Buffering' => 'no',
            'Content-Transfer-Encoding' => 'binary',
        ]);
    }
}
