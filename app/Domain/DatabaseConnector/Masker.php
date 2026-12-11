<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

/**
 * Masks sensitive values in previews, and decides which columns must never be
 * ingested at all. Heuristic by column NAME, deliberately over-eager: a masked
 * non-sensitive value costs a glance; an unmasked password/ID costs a breach.
 */
final class Masker
{
    /** Never imported, never shown. */
    private const SECRET = '/(pass(word|wd)?|pwd|secret|token|api[_-]?key|salt|hash|otp|pin|cvv|private[_-]?key|credential)/i';

    /** Imported on request, but masked in previews. */
    private const PERSONAL = '/(email|e[_-]?mail|phone|mobile|contact|aadhaar|aadhar|ssn|passport|pan[_-]?(no|number)?$|dob|birth|address|account[_-]?(no|number)|iban|card|salary|income|religion|caste)/i';

    public static function isSecret(string $column): bool
    {
        return (bool) preg_match(self::SECRET, $column);
    }

    public static function isPersonal(string $column): bool
    {
        return (bool) preg_match(self::PERSONAL, $column);
    }

    /** @return mixed */
    public static function mask(string $column, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }

        if (self::isSecret($column)) {
            return '••••••';
        }

        if (! self::isPersonal($column)) {
            return is_string($value) && mb_strlen($value) > 200 ? mb_substr($value, 0, 200).'…' : $value;
        }

        $s = (string) $value;

        if (str_contains($s, '@')) {
            [$local, $domain] = explode('@', $s, 2);

            return mb_substr($local, 0, 1).'***@'.$domain;
        }

        $len = mb_strlen($s);

        return $len <= 4 ? str_repeat('•', $len) : str_repeat('•', $len - 3).mb_substr($s, -3);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function maskRow(array $row): array
    {
        $out = [];

        foreach ($row as $k => $v) {
            $out[$k] = self::mask((string) $k, $v);
        }

        return $out;
    }
}
