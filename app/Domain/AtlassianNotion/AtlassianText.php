<?php

declare(strict_types=1);

namespace App\Domain\AtlassianNotion;

use App\Domain\Microsoft\TextExcerpt;

/** Pure text extraction and clipping helpers for Notion, Confluence HTML, and Jira ADF. No I/O. */
final class AtlassianText
{
    private const NOTION_BLOCK_TYPES = [
        'paragraph',
        'heading_1',
        'heading_2',
        'heading_3',
        'bulleted_list_item',
        'numbered_list_item',
        'to_do',
    ];

    public static function clip(string $text, int $max): string
    {
        return TextExcerpt::clip($text, $max);
    }

    public static function htmlExcerpt(string $html, int $max): string
    {
        return TextExcerpt::clip(TextExcerpt::fromHtml($html), $max);
    }

    public static function label(string $s): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s)), 0, 255);
    }

    /** @param array<int, mixed> $richText */
    public static function notionRichText(array $richText): string
    {
        $parts = [];

        foreach ($richText as $segment) {
            if (! is_array($segment)) {
                continue;
            }

            $text = (string) ($segment['plain_text'] ?? ($segment['text']['content'] ?? ''));

            if ($text !== '') {
                $parts[] = $text;
            }
        }

        return implode('', $parts);
    }

    /** @param array<string, mixed> $item a Notion page or database object */
    public static function notionTitle(array $item): string
    {
        if (($item['object'] ?? '') === 'database') {
            $title = self::notionRichText((array) ($item['title'] ?? []));

            return $title !== '' ? self::label($title) : (string) ($item['id'] ?? 'Untitled database');
        }

        foreach ((array) ($item['properties'] ?? []) as $prop) {
            if (is_array($prop) && ($prop['type'] ?? '') === 'title') {
                $title = self::notionRichText((array) ($prop['title'] ?? []));

                if ($title !== '') {
                    return self::label($title);
                }
            }
        }

        return (string) ($item['id'] ?? 'Untitled page');
    }

    /** @param array<string, mixed> $properties */
    public static function notionPropertiesSummary(array $properties, int $max = 600): string
    {
        $parts = [];

        foreach ($properties as $name => $prop) {
            if (! is_array($prop) || ($prop['type'] ?? '') === 'title') {
                continue;
            }

            $val = self::notionPropertyValue($prop);

            if ($val !== '') {
                $parts[] = self::label((string) $name).': '.$val;
            }
        }

        return self::clip(implode(' | ', $parts), $max);
    }

    /** @param array<string, mixed> $prop */
    private static function notionPropertyValue(array $prop): string
    {
        $type = (string) ($prop['type'] ?? '');

        return match ($type) {
            'rich_text' => self::notionRichText((array) ($prop['rich_text'] ?? [])),
            'select' => (string) ($prop['select']['name'] ?? ''),
            'status' => (string) ($prop['status']['name'] ?? ''),
            'multi_select' => implode(', ', array_filter(array_map(fn ($o) => is_array($o) ? (string) ($o['name'] ?? '') : '', (array) ($prop['multi_select'] ?? [])))),
            'number' => isset($prop['number']) && is_numeric($prop['number']) ? (string) $prop['number'] : '',
            'checkbox' => array_key_exists('checkbox', $prop) ? ($prop['checkbox'] ? 'true' : 'false') : '',
            'date' => self::notionDate((array) ($prop['date'] ?? [])),
            'url' => (string) ($prop['url'] ?? ''),
            'email' => (string) ($prop['email'] ?? ''),
            'phone_number' => (string) ($prop['phone_number'] ?? ''),
            'people' => implode(', ', array_filter(array_map(fn ($p) => is_array($p) ? (string) ($p['name'] ?? $p['id'] ?? '') : '', (array) ($prop['people'] ?? [])))),
            default => '',
        };
    }

    /** @param array<string, mixed> $date */
    private static function notionDate(array $date): string
    {
        $start = (string) ($date['start'] ?? '');
        $end = (string) ($date['end'] ?? '');

        if ($start === '') {
            return '';
        }

        return $end !== '' ? $start.' → '.$end : $start;
    }

    /** @param array<int, mixed> $blocks */
    public static function notionBlocksExcerpt(array $blocks): string
    {
        $lines = [];

        foreach ($blocks as $block) {
            if (! is_array($block)) {
                continue;
            }

            $type = (string) ($block['type'] ?? '');

            if (! in_array($type, self::NOTION_BLOCK_TYPES, true)) {
                continue;
            }

            $node = (array) ($block[$type] ?? []);
            $text = trim(self::notionRichText((array) ($node['rich_text'] ?? [])));

            if ($text === '') {
                continue;
            }

            if ($type === 'to_do') {
                $text = (! empty($node['checked']) ? '[x] ' : '[ ] ').$text;
            } elseif ($type === 'bulleted_list_item' || $type === 'numbered_list_item') {
                $text = '- '.$text;
            }

            $lines[] = $text;
        }

        return implode("\n", $lines);
    }

    /** Recursively extracts plain text from Jira Atlassian Document Format (ADF) or plain strings. */
    public static function adfToPlainText(mixed $node): string
    {
        if (is_string($node)) {
            return $node;
        }

        if (! is_array($node)) {
            return '';
        }

        $type = (string) ($node['type'] ?? '');

        if ($type === 'text') {
            return (string) ($node['text'] ?? '');
        }

        if ($type === 'hardBreak') {
            return "\n";
        }

        $children = (array) ($node['content'] ?? []);
        $parts = [];

        foreach ($children as $child) {
            $piece = self::adfToPlainText($child);

            if ($piece !== '') {
                $parts[] = $piece;
            }
        }

        $joined = implode($type === 'paragraph' || $type === 'heading' ? '' : "\n", $parts);

        if ($type === 'listItem' && $joined !== '') {
            return '- '.$joined;
        }

        return $joined;
    }
}
