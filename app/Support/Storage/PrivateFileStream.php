<?php

namespace App\Support\Storage;

use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PrivateFileStream
{
    public function download(
        string $storageKey,
        string $originalName,
        string $mimeType
    ): StreamedResponse {
        // Reject unsafe or absolute storage paths.
        if (
            $storageKey === ''
            || str_contains($storageKey, "\0")
            || str_contains($storageKey, '\\')
            || str_starts_with($storageKey, '/')
            || preg_match('/(?:^|\/)\.\.?($|\/)/', $storageKey)
        ) {
            abort(404);
        }

        $disk = Storage::disk('private');

        if (! $disk->exists($storageKey)) {
            abort(404);
        }

        // Keep only the filename and remove control characters.
        $safeName = basename(str_replace('\\', '/', $originalName));
        $safeName = preg_replace('/[\x00-\x1F\x7F]/', '', $safeName);

        if ($safeName === '' || $safeName === '.' || $safeName === '..') {
            $safeName = 'attachment';
        }

        $safeMimeType = preg_match(
            '/\A[a-zA-Z0-9][a-zA-Z0-9!#$&^_.+-]*\/[a-zA-Z0-9][a-zA-Z0-9!#$&^_.+-]*\z/',
            $mimeType
        ) ? $mimeType : 'application/octet-stream';

        return response()->streamDownload(
            function () use ($disk, $storageKey): void {
                $stream = $disk->readStream($storageKey);

                if (! is_resource($stream)) {
                    throw new RuntimeException('Unable to read private attachment.');
                }

                try {
                    fpassthru($stream);
                } finally {
                    fclose($stream);
                }
            },
            $safeName,
            [
                'Content-Type' => $safeMimeType,
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
            ],
        );
    }
}
