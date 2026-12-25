<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\SubscriberMagnet;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class SubscriberMagnetFileController extends Controller
{
    public function show(SubscriberMagnet $magnet): StreamedResponse
    {
        abort_unless($magnet->is_active, 404);

        $path = ltrim((string) $magnet->file_path, '/');
        abort_unless(
            $path !== ''
            && str_starts_with($path, 'subscriber-magnets/')
            && ! str_contains($path, '..'),
            404
        );

        $disk = null;
        foreach (['local', 'public'] as $candidate) {
            if (Storage::disk($candidate)->exists($path)) {
                $disk = $candidate;
                break;
            }
        }

        abort_if($disk === null, 404);

        return Storage::disk($disk)->download($path, basename($path), [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
