<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Services\Membership\BuhlerConditionsPreparation;
use App\Services\Membership\BuhlerPrivateStorage;
use App\Support\Impersonation;
use App\Support\RoleGate;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Renderless;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

class BuhlerXxxiConditionsStaging extends Page
{
    use WithFileUploads {
        _startUpload as private startCheckedUpload;
        _finishUpload as private finishCheckedUpload;
        _removeUpload as private removeCheckedUpload;
    }

    protected static ?string $slug = 'buhler-xxxi-conditions-staging';

    protected static ?string $title = 'Бюлер XXXI и XXXII: закрытая подготовка файлов';

    protected static bool $shouldRegisterNavigation = false;

    protected static string $view = 'filament.pages.buhler-xxxi-conditions-staging';

    private const FILE = 'conditions.pdf';

    public bool $confirmPreparation = false;

    public string $supplement = 'xxxi';

    public ?TemporaryUploadedFile $pdf = null;

    public static function canAccess(): bool
    {
        return (self::available('xxxi') || self::available('xxxii'))
            && RoleGate::isSuperAdmin()
            && ! Impersonation::isActive();
    }

    private static function stagingEnabled(string $supplement): bool
    {
        return isset(BuhlerConditionsPreparation::DOCS[$supplement])
            && config("buhler_conditions_admin.{$supplement}_staging", false) === true;
    }

    private static function available(string $supplement): bool
    {
        return self::stagingEnabled($supplement) || BuhlerConditionsPreparation::enabled($supplement);
    }

    public function updatedSupplement(): void
    {
        $this->reset('confirmPreparation');
    }

    public function mount(): void
    {
        if (! self::available('xxxi')) {
            $this->supplement = 'xxxii';
        }
    }

    // Runs on initial page view and each Livewire request, before upload or submit.
    public function boot(): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(app(BuhlerPrivateStorage::class)->root() !== null, 503);
        // PREPARE uses no Livewire temporary file. If uploads are enabled at
        // all, fail the entire upload-capable component closed on unsafe temp.
        if (self::stagingEnabled('xxxi') || self::stagingEnabled('xxxii')) {
            abort_unless($this->hasPrivateStorage(), 503);
        }
    }

    private function assertUploadAllowed($name): void
    {
        abort_unless(static::canAccess() && $name === 'pdf' && self::stagingEnabled($this->supplement), 403);
        abort_unless($this->hasPrivateStorage() && app(BuhlerPrivateStorage::class)->root() !== null, 503);
    }

    #[Renderless]
    public function _startUpload($name, $fileInfo, $isMultiple)
    {
        $this->assertUploadAllowed($name);
        abort_if($isMultiple, 403);
        $this->startCheckedUpload($name, $fileInfo, $isMultiple);
    }

    public function _finishUpload($name, $tmpPath, $isMultiple, $append = false)
    {
        $this->assertUploadAllowed($name);
        abort_if($isMultiple || $append, 403);
        $this->finishCheckedUpload($name, $tmpPath, $isMultiple, $append);
    }

    public function _removeUpload($name, $tmpFilename)
    {
        $this->assertUploadAllowed($name);
        $this->removeCheckedUpload($name, $tmpFilename);
    }

    public function stage(): void
    {
        $file = $this->pdf;
        $deleteTemporary = false;
        try {
            $this->assertUploadAllowed('pdf');

            $deleteTemporary = $file instanceof TemporaryUploadedFile && $this->isEligibleTemporary($file);
            $supplement = $this->supplement;
            abort_unless(self::stagingEnabled($supplement), 403);
            $artifact = BuhlerConditionsPreparation::DOCS[$supplement];
            $expectedSha256 = $this->expectedSha256($supplement);
            BuhlerConditionsPreparation::assertCanonicalContext($supplement);

            if (! $deleteTemporary || $file->getSize() !== $artifact['bytes']) {
                $this->invalidPdf();
            }

            $stream = $file->readStream();
            if (! is_resource($stream)) {
                $this->invalidPdf();
            }

            try {
                $contents = stream_get_contents($stream, $artifact['bytes'] + 1);
            } finally {
                fclose($stream);
            }

            if (! is_string($contents) || strlen($contents) !== $artifact['bytes']
                || (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents) !== 'application/pdf'
                || ! hash_equals($expectedSha256, hash('sha256', $contents))) {
                $this->invalidPdf();
            }

            $this->stageVerified($artifact['directory'], $contents, $artifact['bytes'], $expectedSha256);
        } finally {
            if ($deleteTemporary && $this->isEligibleTemporary($file)) {
                $file->delete();
            }
            $this->reset('pdf');
        }

        Notification::make()->success()->title('Файл сохранён. Доступ ученикам не открыт.')->send();
    }

    protected function expectedSha256(string $supplement): string
    {
        return BuhlerConditionsPreparation::DOCS[$supplement]['sha256'];
    }

    public function prepare(): void
    {
        abort_unless(static::canAccess() && $this->confirmPreparation, 403);
        abort_unless(BuhlerConditionsPreparation::enabled($this->supplement), 403);
        try {
            app(BuhlerConditionsPreparation::class)->prepare($this->supplement);
        } finally {
            $this->reset('confirmPreparation');
        }

        Notification::make()->success()->title('Проверенный PDF подготовлен. Доступ ученикам не открыт.')->send();
    }

    private function invalidPdf(): never
    {
        throw ValidationException::withMessages(['pdf' => 'Нужен проверенный PDF только с условиями выбранного урока.']);
    }

    private function hasPrivateStorage(): bool
    {
        $disk = config('livewire.temporary_file_upload.disk') ?: config('filesystems.default');
        $directory = config('livewire.temporary_file_upload.directory') ?: 'livewire-tmp';
        if ($disk !== 'local' || $directory !== 'livewire-tmp'
            || config('filesystems.disks.local.driver') !== 'local'
            || config('filesystems.disks.public.driver') !== 'local'
            || config('filesystems.disks.local.visibility', 'private') !== 'private'
            || config('filesystems.disks.local.directory_visibility', 'private') !== 'private'
            || config('filesystems.disks.local.permissions.file.private', 0600) !== 0600
            || config('filesystems.disks.local.permissions.dir.private', 0700) !== 0700
            || config('filesystems.disks.local.serve', false) !== false
            || ! function_exists('posix_geteuid')) {
            return false;
        }

        $root = $this->trustedLocalRoot();
        $publicDisk = realpath(Storage::disk('public')->path('')) ?: Storage::disk('public')->path('');
        $webRoot = realpath(public_path());
        if (! is_string($root) || ! is_string($webRoot)) {
            return false;
        }
        $tmp = $root.'/livewire-tmp';
        if ($this->metadata($tmp) !== false && ! $this->isPrivateDirectory($tmp)) {
            return false;
        }

        $within = static fn (string $candidate, string $ancestor): bool => $candidate === rtrim($ancestor, '/')
            || str_starts_with($candidate, rtrim($ancestor, '/').'/');

        foreach ([$webRoot, $publicDisk, ...array_values(config('filesystems.links', []))] as $exposed) {
            if (! is_string($exposed) || $exposed === '') {
                return false;
            }
            $exposed = realpath($exposed) ?: $exposed;
            if ($within($tmp, $exposed) || $within($exposed, $tmp)) {
                return false;
            }
        }

        return true;
    }

    private function trustedLocalRoot(): ?string
    {
        $root = realpath(Storage::disk('local')->path(''));
        if (! is_string($root)) {
            return null;
        }
        $stat = $this->metadata($root);
        if ($stat === false || ($stat['mode'] & 0170022) !== 0040000
            || ! in_array($stat['uid'], [0, posix_geteuid()], true)) {
            return null;
        }

        return $root;
    }

    private function isEligibleTemporary(TemporaryUploadedFile $file): bool
    {
        $path = $file->getRealPath();
        $expectedDir = realpath(FileUploadConfiguration::storage()->path(FileUploadConfiguration::directory()));

        if (! is_string($expectedDir) || dirname($path) !== $expectedDir || ! $this->isPrivateDirectory($expectedDir)) {
            return false;
        }

        // Livewire may create a 0644 temporary file with the process umask.
        // Its 0700 parent blocks traversal; never accept links or editable files.
        $stat = $this->metadata($path);

        return $stat !== false && $stat['uid'] === posix_geteuid() && $stat['nlink'] === 1
            && in_array($stat['mode'] & 0177777, [0100600, 0100640, 0100644], true);
    }

    /** Read metadata without following a terminal symlink or a stale stat cache. */
    private function metadata(string $path): array|false
    {
        clearstatcache(true, $path);

        return @lstat($path);
    }

    private function isPrivateDirectory(string $path): bool
    {
        $stat = $this->metadata($path);

        return $stat !== false && $stat['uid'] === posix_geteuid() && ($stat['mode'] & 0177777) === 0040700;
    }

    private function isPrivateFile(string $path): bool
    {
        $stat = $this->metadata($path);

        return $stat !== false && $stat['uid'] === posix_geteuid() && ($stat['mode'] & 0177777) === 0100600
            && $stat['nlink'] === 1;
    }

    private function stageVerified(string $directory, string $contents, int $bytes, string $sha256): void
    {
        // Deliberately not under paid-supplements. A live READY marker can
        // never serve staged bytes; promotion is a separate operator action.
        $root = app(BuhlerPrivateStorage::class)->root();
        abort_unless(is_string($root), 503);
        $dir = $root.'/'.BuhlerConditionsPreparation::STAGING_ROOT.'/'.$directory;
        foreach ([dirname($dir), $dir] as $part) {
            if ($this->metadata($part) === false) {
                abort_unless(@mkdir($part, 0700) || $this->isPrivateDirectory($part), 503);
            }
            abort_unless($this->isPrivateDirectory($part), 409);
        }

        $target = $dir.'/'.self::FILE;
        if ($this->metadata($target) !== false) {
            abort_unless($this->isPrivateFile($target)
                && hash_equals($sha256, (string) hash_file('sha256', $target)), 409);

            return;
        }

        $candidate = tempnam($dir, '.stage-');
        abort_unless(is_string($candidate), 503);
        try {
            abort_unless(dirname($candidate) === $dir && @chmod($candidate, 0600)
                && $this->isPrivateFile($candidate), 503);
            abort_unless(file_put_contents($candidate, $contents) === $bytes, 503);
            abort_unless(hash_equals($sha256, (string) hash_file('sha256', $candidate)), 503);
            // The same-directory link atomically installs complete bytes and
            // fails if a different request has already claimed the target.
            abort_unless(@link($candidate, $target), 409);
        } finally {
            @unlink($candidate);
        }
    }
}
