<?php

declare(strict_types=1);

namespace App\Jobs;

use AnourValar\EloquentSerialize\Facades\EloquentSerializeFacade;
use Filament\Actions\Exports\Jobs\PrepareCsvExport;

class PrepareUnissuedCertificatesExport extends PrepareCsvExport
{
    public function handle(): void
    {
        if ($this->records === null) {
            // A CSV worker reloads every filtered document for its student IDs.
            // Send a student to one worker only, even when their documents span chunks.
            $this->records = EloquentSerializeFacade::unserialize($this->query)->toBase()
                ->select(['users.id', 'users.name'])
                ->distinct()
                ->cursor()
                ->pluck('id')
                ->all();
        }

        parent::handle();
    }
}
