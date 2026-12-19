<?php

namespace App\Support\Attachments;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use ZipArchive;

final class AttachmentValidator
{
    public const MAX_SIZE_BYTES = 10 * 1024 * 1024;

    private const FORMATS = [
        'jpg' => [
            'mime_types' => ['image/jpeg', 'image/pjpeg'],
            'mime_type' => 'image/jpeg',
        ],
        'jpeg' => [
            'mime_types' => ['image/jpeg', 'image/pjpeg'],
            'mime_type' => 'image/jpeg',
        ],
        'png' => [
            'mime_types' => ['image/png', 'image/x-png'],
            'mime_type' => 'image/png',
        ],
        'gif' => [
            'mime_types' => ['image/gif'],
            'mime_type' => 'image/gif',
        ],
        'webp' => [
            'mime_types' => ['image/webp'],
            'mime_type' => 'image/webp',
        ],
        'pdf' => [
            'mime_types' => ['application/pdf'],
            'mime_type' => 'application/pdf',
        ],
        'doc' => [
            'mime_types' => [
                'application/msword',
                'application/vnd.ms-word',
                'application/x-msword',
                'application/x-ole-storage',
                'application/cdfv2',
                'application/vnd.ms-office',
            ],
            'mime_type' => 'application/msword',
        ],
        'docx' => [
            'mime_types' => [
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/zip',
                'application/x-zip-compressed',
            ],
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ],
        'xls' => [
            'mime_types' => [
                'application/vnd.ms-excel',
                'application/msexcel',
                'application/x-msexcel',
                'application/x-ole-storage',
                'application/cdfv2',
                'application/vnd.ms-office',
            ],
            'mime_type' => 'application/vnd.ms-excel',
        ],
        'xlsx' => [
            'mime_types' => [
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/zip',
                'application/x-zip-compressed',
            ],
            'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ],
        'txt' => [
            'mime_types' => ['text/plain'],
            'mime_type' => 'text/plain',
        ],
        'csv' => [
            'mime_types' => ['text/csv', 'text/plain', 'application/csv', 'text/x-csv'],
            'mime_type' => 'text/csv',
        ],
    ];

    public function validate(UploadedFile $file): array
    {
        if (! $file->isValid()) {
            $this->fail('The file could not be uploaded.');
        }

        $path = $file->getRealPath();

        if ($path === false || ! is_file($path)) {
            $this->fail('The file could not be read.');
        }

        $size = $file->getSize();

        if (! is_int($size) || $size <= 0) {
            $this->fail('Empty files are not allowed.');
        }

        if ($size > self::MAX_SIZE_BYTES) {
            $this->fail('Attachments may not be larger than 10 MB.');
        }

        $originalName = $this->safeOriginalName($file->getClientOriginalName());
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if (! isset(self::FORMATS[$extension])) {
            $this->fail('This attachment format is not allowed.');
        }

        $format = self::FORMATS[$extension];
        $detectedMimeType = $this->detectMimeType($path);

        if (! in_array($detectedMimeType, $format['mime_types'], true)) {
            $this->fail('The file MIME type does not match its extension.');
        }

        if (! $this->signatureMatches($path, $extension)) {
            $this->fail('The file content does not match an allowed format.');
        }

        return [
            'extension' => $extension,
            'original_name' => $originalName,
            'mime_type' => $format['mime_type'],
            'size_bytes' => $size,
        ];
    }

    private function safeOriginalName(string $originalName): string
    {
        $name = basename(str_replace('\\', '/', $originalName));
        $name = preg_replace('/[\x00-\x1F\x7F]/', '', $name) ?? '';

        if ($name === '' || $name === '.' || $name === '..') {
            $this->fail('The file name is invalid.');
        }

        if (mb_strlen($name) <= 255) {
            return $name;
        }

        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $baseName = pathinfo($name, PATHINFO_FILENAME);
        $suffix = $extension === '' ? '' : '.'.$extension;

        return mb_substr($baseName, 0, 255 - mb_strlen($suffix)).$suffix;
    }

    private function detectMimeType(string $path): string
    {
        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        if (! is_string($mimeType)) {
            return '';
        }

        return strtolower(trim(explode(';', $mimeType)[0]));
    }

    private function signatureMatches(string $path, string $extension): bool
    {
        $prefix = $this->readPrefix($path);

        if ($prefix === '') {
            return false;
        }

        return match ($extension) {
            'jpg', 'jpeg' => str_starts_with($prefix, "\xFF\xD8\xFF"),
            'png' => str_starts_with($prefix, "\x89PNG\r\n\x1A\n"),
            'gif' => str_starts_with($prefix, 'GIF87a')
                || str_starts_with($prefix, 'GIF89a'),
            'webp' => strlen($prefix) >= 12
                && substr($prefix, 0, 4) === 'RIFF'
                && substr($prefix, 8, 4) === 'WEBP',
            'pdf' => str_starts_with($prefix, '%PDF-'),
            'doc', 'xls' => str_starts_with($prefix, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"),
            'docx', 'xlsx' => $this->isValidOoxmlPackage($path, $extension),
            'txt', 'csv' => $this->isPlainText($prefix),
            default => false,
        };
    }

    private function readPrefix(string $path, int $length = 8192): string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return '';
        }

        try {
            $prefix = fread($handle, $length);
        } finally {
            fclose($handle);
        }

        return is_string($prefix) ? $prefix : '';
    }

    private function isValidOoxmlPackage(string $path, string $extension): bool
    {
        $prefix = $this->readPrefix($path, 4);

        if (
            ! str_starts_with($prefix, "PK\x03\x04")
            && ! str_starts_with($prefix, "PK\x05\x06")
            && ! str_starts_with($prefix, "PK\x07\x08")
        ) {
            return false;
        }

        $archive = new ZipArchive;
        $opened = $archive->open($path);

        if ($opened !== true) {
            return false;
        }

        try {
            $contentTypes = $archive->getFromName('[Content_Types].xml');

            if (! is_string($contentTypes)) {
                return false;
            }

            $mainPart = $extension === 'docx'
                ? 'word/document.xml'
                : 'xl/workbook.xml';
            $contentType = $extension === 'docx'
                ? 'wordprocessingml.document.main+xml'
                : 'spreadsheetml.sheet.main+xml';

            return $archive->locateName($mainPart) !== false
                && str_contains($contentTypes, $contentType);
        } finally {
            $archive->close();
        }
    }

    private function isPlainText(string $prefix): bool
    {
        if (str_contains($prefix, "\0")) {
            return false;
        }

        $trimmed = ltrim($prefix, " \t\r\n");

        if (str_starts_with($trimmed, "\xEF\xBB\xBF")) {
            $trimmed = ltrim(substr($trimmed, 3), " \t\r\n");
        }

        if ($trimmed === '') {
            return false;
        }

        if (preg_match('/^(?:<\?xml[^>]*>\s*)?<svg\b/i', $trimmed) === 1) {
            return false;
        }

        foreach ([
            "\xFF\xD8\xFF",
            "\x89PNG\r\n\x1A\n",
            'GIF87a',
            'GIF89a',
            '%PDF-',
            "PK\x03\x04",
            "PK\x05\x06",
            "PK\x07\x08",
            "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1",
            "\x7FELF",
            'MZ',
            '#!/',
        ] as $unsafePrefix) {
            if (str_starts_with($trimmed, $unsafePrefix)) {
                return false;
            }
        }

        return true;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages([
            'file' => $message,
        ]);
    }
}
