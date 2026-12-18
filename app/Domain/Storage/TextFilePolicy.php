<?php

declare(strict_types=1);

namespace App\Domain\Storage;

use App\Domain\Microsoft\TextExcerpt;

/** Shared file-type and bounded text excerpt policy for S3 and Local File System sources. */
final class TextFilePolicy
{
    public const TEXT_EXTENSIONS = ['txt', 'md', 'csv', 'json', 'html', 'htm', 'xml', 'log'];

    private const MIME_BY_EXT = [
        'txt' => 'text/plain',
        'md' => 'text/markdown',
        'csv' => 'text/csv',
        'json' => 'application/json',
        'html' => 'text/html',
        'htm' => 'text/html',
        'xml' => 'application/xml',
        'log' => 'text/plain',
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    public static function extension(string $filename): string
    {
        return strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    }

    public static function isTextLike(string $filename, string $mime = ''): bool
    {
        $ext = self::extension($filename);

        if (in_array($ext, self::TEXT_EXTENSIONS, true)) {
            return true;
        }

        return $mime !== '' && str_starts_with(strtolower($mime), 'text/');
    }

    public static function guessMime(string $filename): string
    {
        $ext = self::extension($filename);

        return self::MIME_BY_EXT[$ext] ?? 'application/octet-stream';
    }

    public static function excerpt(string $rawBody, string $filename, int $maxChars, string $mime = ''): string
    {
        if ($rawBody === '') {
            return '';
        }

        $ext = self::extension($filename);
        $isHtml = in_array($ext, ['html', 'htm'], true) || strtolower($mime) === 'text/html';

        return TextExcerpt::clip($isHtml ? TextExcerpt::fromHtml($rawBody) : $rawBody, $maxChars);
    }
}
