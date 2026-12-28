<?php

declare(strict_types=1);

namespace App\Support\Backup;

use Illuminate\Support\Facades\Context;
use Spatie\Backup\Events\BackupZipWasCreated;
use Spatie\Backup\Tasks\Backup\BackupJob as SpatieBackupJob;
use Spatie\Backup\Tasks\Backup\Manifest;

/**
 * Spatie 10.3.1 with LiveTreeZip and the exact ZIP for the synchronous success event.
 */
class BackupJob extends SpatieBackupJob
{
    protected function copyToBackupDestinations(string $path): void
    {
        // BackupWasSuccessful carries the destination, not the filename. A
        // directory scan could select another run's ZIP while it is being written.
        if (! config('backup.backup.split_upload.defer_upload')) {
            parent::copyToBackupDestinations($path);

            return;
        }

        Context::scope(fn () => parent::copyToBackupDestinations($path), hidden: [
            DeferredYandexUpload::SOURCE => $path,
        ]);
    }

    protected function createZipContainingEveryFileInManifest(Manifest $manifest): string
    {
        backupLogger()->info("Zipping {$manifest->count()} files and directories...");

        $pathToZip = $this->temporaryDirectory->path($this->config->backup->destination->filenamePrefix.$this->filename);

        $zip = LiveTreeZip::createForManifest($manifest, $pathToZip);

        backupLogger()->info("Created zip containing {$zip->count()} files and directories. Size is {$zip->humanReadableSize()}");

        event(new BackupZipWasCreated($pathToZip));

        if ($this->config->backup->verifyBackup) {
            $this->verifyBackup($pathToZip, $manifest->count());
        }

        return $pathToZip;
    }
}
