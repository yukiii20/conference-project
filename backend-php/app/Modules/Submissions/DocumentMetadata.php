<?php

declare(strict_types=1);

namespace App\Modules\Submissions;

use App\Core\BadRequestError;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use ZipArchive;

final class DocumentMetadata
{
    /** Largest uncompressed XML part read from an Office file (real documents' parts are a few MB). */
    private const MAX_PART_BYTES = 64 * 1024 * 1024;

    public static function strip(string $bytes, string $source, string $extension): string
    {
        return match ($extension) {
            'pdf' => self::pdf($bytes, $source),
            'docx', 'pptx' => self::office($bytes),
            default => $bytes,
        };
    }

    private static function pdf(string $bytes, string $source): string
    {
        $qpdf = (new ExecutableFinder())->find('qpdf')
            ?? throw new \RuntimeException('PDF metadata removal is unavailable.');
        $target = self::temp();
        try {
            // The uploaded filename never reaches the command. Process passes an argument vector.
            $process = new Process([$qpdf, '--remove-info', '--remove-metadata', $source, $target]);
            $process->setTimeout(30)->disableOutput();
            try {
                $exit = $process->run();
            } catch (ProcessStartFailedException) {
                throw new \RuntimeException('PDF metadata removal is unavailable.');
            }
            if (!in_array($exit, [0, 3], true)) {
                return $bytes;
            }
            $clean = file_get_contents($target);
            return $clean !== false && str_starts_with($clean, '%PDF') ? $clean : $bytes;
        } finally {
            unlink($target);
        }
    }

    private static function office(string $bytes): string
    {
        $path = self::temp();
        try {
            if (file_put_contents($path, $bytes) !== strlen($bytes)) {
                throw new \RuntimeException('Could not create the document workspace.');
            }
            $archive = new ZipArchive();
            if ($archive->open($path) !== true) {
                return $bytes;
            }
            try {
                $properties = [
                    'docProps/core.xml' => ['dc:creator', 'cp:lastModifiedBy'],
                    'docProps/app.xml' => ['Company', 'Manager'],
                    'docProps/custom.xml' => ['vt:lpwstr', 'vt:lpstr', 'vt:bstr'],
                ];
                // Every part read below is decompressed into PHP memory. A small upload can declare parts that expand
                // to gigabytes (memory_limit 512M per worker); refuse it rather than skip the part, which would leave
                // author metadata in a double-blind file (code review audit, CR-10).
                for ($index = 0; $index < $archive->numFiles; $index++) {
                    if ((int) ($archive->statIndex($index)['size'] ?? 0) > self::MAX_PART_BYTES) {
                        throw new BadRequestError('This document could not be processed: one of its parts is too large.');
                    }
                }
                foreach ($properties as $name => $tags) {
                    $xml = $archive->getFromName($name);
                    if ($xml === false) {
                        continue;
                    }
                    foreach ($tags as $tag) {
                        $xml = preg_replace("~<$tag(\\s[^>]*)?>[\\s\\S]*?</$tag>~", "<$tag\$1></$tag>", $xml);
                    }
                    $archive->addFromString($name, $xml);
                }
                for ($index = 0; $index < $archive->numFiles; $index++) {
                    $name = $archive->getNameIndex($index);
                    if (preg_match('~^(word|ppt)/.*\.xml$~i', $name) !== 1) {
                        continue;
                    }
                    $xml = $archive->getFromIndex($index);
                    if ($xml === false) {
                        continue;
                    }
                    $clean = self::officeAuthors($xml, str_starts_with($name, 'ppt/'));
                    if ($clean !== $xml) {
                        $archive->addFromString($name, $clean);
                    }
                }
            } finally {
                $archive->close();
            }
            $clean = file_get_contents($path);
            return $clean === false ? $bytes : $clean;
        } finally {
            unlink($path);
        }
    }

    private static function officeAuthors(string $xml, bool $powerpoint): string
    {
        $values = ['author' => 'Author', 'initials' => 'A', 'userId' => 'Author', 'providerId' => 'None'];
        foreach ($values as $attribute => $value) {
            $xml = preg_replace('~(\s\w+:' . $attribute . ')=("[^"]*"|\'[^\']*\')~', '$1="' . $value . '"', $xml);
        }
        if ($powerpoint) {
            $xml = preg_replace_callback('~<(\w+:(?:cmAuthor|author))\b([^>]*)>~',
                static function (array $match) use ($values): string {
                    $attributes = $match[2];
                    foreach (['name' => 'Author'] + $values as $attribute => $value) {
                        if ($attribute !== 'author') {
                            $attributes = preg_replace('~(\s' . $attribute . ')=("[^"]*"|\'[^\']*\')~',
                                '$1="' . $value . '"', $attributes);
                        }
                    }
                    return '<' . $match[1] . $attributes . '>';
                }, $xml);
        }
        return $xml;
    }

    private static function temp(): string
    {
        return tempnam(sys_get_temp_dir(), 'cms-document-')
            ?: throw new \RuntimeException('Could not create the document workspace.');
    }
}
