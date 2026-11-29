<?php

declare(strict_types=1);

namespace App\Modules\Submissions;

use App\Core\BadRequestError;
use ZipArchive;

final class SubmissionFileTypes
{
    public const MIME = [
        'pdf' => 'application/pdf', 'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp',
    ];

    public static function extension(string $bytes, string $kind, string $path): string
    {
        $extension = match (true) {
            str_starts_with($bytes, '%PDF') => 'pdf',
            str_starts_with($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") => $kind === 'slides' ? 'ppt' : 'doc',
            str_starts_with($bytes, "\x89PNG\x0D\x0A\x1A\x0A") => 'png',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'jpg',
            substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP' => 'webp',
            str_starts_with($bytes, "PK\x03\x04") => self::officeType($path),
            default => null,
        };
        $allowed = match ($kind) {
            'abstract', 'supplementary' => ['pdf', 'doc', 'docx', 'png', 'jpg', 'webp'],
            'full_paper', 'camera_ready' => ['pdf', 'doc', 'docx'],
            'slides' => ['pdf', 'ppt', 'pptx'],
            default => [],
        };
        if (!in_array($extension, $allowed, true)) {
            throw new BadRequestError('This file type is not allowed.');
        }
        return $extension;
    }

    private static function officeType(string $path): ?string
    {
        $archive = new ZipArchive();
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }
        try {
            // file-type recognizes the Office Open XML package by its part namespace.
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $path = $archive->getNameIndex($index);
                if (str_starts_with($path, 'word/')) {
                    return 'docx';
                }
                if (str_starts_with($path, 'ppt/')) {
                    return 'pptx';
                }
            }
            return null;
        } finally {
            $archive->close();
        }
    }
}
