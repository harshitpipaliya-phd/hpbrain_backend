<?php

declare(strict_types=1);

namespace App\Domain\Slack;

/** Slack message markup to plain text, and message timestamps to ISO time. Pure functions, no I/O. */
final class SlackText
{
    /**
     * @param  array<string, string>  $users user id => display name (optional; unknown ids stay as the id)
     */
    public static function plain(string $text, array $users = []): string
    {
        $text = preg_replace_callback('/<([^<>]+)>/u', function (array $m) use ($users): string {
            $inner = $m[1];
            $parts = explode('|', $inner, 2);
            $target = $parts[0];
            $label = $parts[1] ?? '';

            if (str_starts_with($target, '@')) {
                $id = substr($target, 1);

                return '@'.($users[$id] ?? ($label !== '' ? ltrim($label, '@') : $id));
            }

            if (str_starts_with($target, '#')) {
                return '#'.($label !== '' ? $label : substr($target, 1));
            }

            if (str_starts_with($target, '!')) {
                $special = substr($target, 1);

                if ($label !== '') {
                    return $label[0] === '@' || $label[0] === '#' ? $label : '@'.$label;
                }

                return in_array($special, ['here', 'channel', 'everyone'], true) ? '@'.$special : (str_starts_with($special, 'subteam^') ? '@group' : $special);
            }

            if (preg_match('#^(https?://|mailto:|tel:)#i', $target) === 1) {
                $target = preg_replace('#^(mailto:|tel:)#i', '', $target) ?? $target;

                return $label !== '' && $label !== $target ? $label.' ('.$target.')' : $target;
            }

            return $inner;
        }, $text) ?? $text;

        return str_replace(['&lt;', '&gt;', '&amp;'], ['<', '>', '&'], $text);
    }

    /** "1700000000.000200" -> "2023-11-14T22:13:20Z"; '' when it is not a timestamp. */
    public static function iso(string $ts): string
    {
        return self::validTs($ts) ? gmdate('Y-m-d\TH:i:s\Z', (int) floor((float) $ts)) : '';
    }

    public static function validTs(string $ts): bool
    {
        return preg_match('/^\d{9,11}\.\d{1,6}$/', $ts) === 1;
    }
}
