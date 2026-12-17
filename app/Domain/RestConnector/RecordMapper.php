<?php

declare(strict_types=1);

namespace App\Domain\RestConnector;

/**
 * Turns one JSON record into one stored row. The field map is a WHITELIST: a source
 * field that is not mapped is dropped and never reaches the database.
 */
final class RecordMapper
{
    /** Reads a value by dot path; an exact top-level key wins so keys that contain dots still work. @param array<mixed> $item */
    public static function get(array $item, string $path): mixed
    {
        if (array_key_exists($path, $item)) {
            return $item[$path];
        }

        $cur = $item;

        foreach (explode('.', $path) as $seg) {
            if (! is_array($cur) || ! array_key_exists($seg, $cur)) {
                return null;
            }

            $cur = $cur[$seg];
        }

        return $cur;
    }

    public static function text(mixed $v, int $max): string
    {
        if ($v === null) {
            return '';
        }

        if (is_bool($v)) {
            $s = $v ? 'true' : 'false';
        } elseif (is_scalar($v)) {
            $s = (string) $v;
        } else {
            $s = (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) : $s;
    }

    /**
     * @param  array<mixed>  $item
     * @param  array<string, string>  $fieldMap  source path => column
     * @return array<string, string>|null  null when the record has no usable id
     */
    public static function row(array $item, array $fieldMap, string $idField, string $connectionId): ?array
    {
        $id = self::get($item, $idField);

        if (! is_scalar($id) || trim((string) $id) === '') {
            return null;
        }

        $max = (int) config('brain.rest_connector.value_max_chars', 4000);
        $out = [];

        foreach ($fieldMap as $src => $col) {
            $out[$col] = self::text(self::get($item, (string) $src), $max);
        }

        $key = 'rest:'.(string) $id;
        $out['_src_connection'] = $connectionId;
        $out['_src_key'] = strlen($key) > 190 ? substr($key, 0, 120).':'.sha1($key) : $key;

        return $out;
    }

    /** True when $a sorts after $b: numbers numerically, dates by time, otherwise as text. */
    public static function greater(string $a, string $b): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a > (float) $b;
        }

        $ta = strtotime($a);
        $tb = strtotime($b);

        return $ta !== false && $tb !== false ? $ta > $tb : strcmp($a, $b) > 0;
    }
}
