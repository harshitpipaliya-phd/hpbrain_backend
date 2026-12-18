<?php

declare(strict_types=1);

namespace App\Domain\Microsoft;

/** Turns downloaded or Graph-supplied text into a bounded, valid-UTF-8 excerpt. Pure functions, no I/O. */
final class TextExcerpt
{
    /** Readable text from HTML: scripts/styles dropped, tags stripped, entities decoded. */
    public static function fromHtml(string $html): string
    {
        $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', ' ', $html) ?? $html;
        $html = preg_replace('#<(br|/p|/div|/li|/tr|/h[1-6])\b[^>]*>#i', "\n", $html) ?? $html;

        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** Valid UTF-8, no BOM, tidy whitespace, at most $max characters. */
    public static function clip(string $text, int $max): string
    {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[^\S\n]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/ ?\n ?/u', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return mb_substr(trim($text), 0, max(0, $max));
    }
}
