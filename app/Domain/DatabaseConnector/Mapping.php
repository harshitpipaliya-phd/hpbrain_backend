<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

/**
 * The Organization Data Mapping: the ONLY thing that authorises a read.
 *
 * normalize() copies out the known keys and nothing else, so whatever the
 * client posted, the stored (and hashed) mapping contains only fields the
 * validator and ScopedReader understand. hash() is what an approval binds to:
 * change one filter value and the approval no longer matches.
 */
final class Mapping
{
    public const DOMAINS = ['generic', 'students', 'teachers', 'staff', 'attendance', 'fees', 'academic', 'departments', 'hr', 'operations'];
    public const SCOPE_TYPES = ['column', 'parent', 'reference', 'single_tenant'];
    public const FIELD_KEYS = ['subject', 'measure', 'state', 'category', 'timestamp', 'owner', 'quantity'];

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public static function normalize(array $in): array
    {
        $mode = ($in['mode'] ?? 'multi_tenant') === 'single_tenant' ? 'single_tenant' : 'multi_tenant';
        $org = (array) ($in['source_organization'] ?? []);

        $out = [
            'version' => 1,
            'mode' => $mode,
            'single_tenant_confirmed' => $mode === 'single_tenant' && ($in['single_tenant_confirmed'] ?? false) === true,
            'source_organization' => [
                'table'       => self::str($org['table'] ?? null),
                'pk_column'   => self::str($org['pk_column'] ?? null),
                'value'       => self::str($org['value'] ?? null),
                'name_column' => self::str($org['name_column'] ?? null),
                // Recorded server-side when the organization is selected; the
                // sync refuses to run if the source row's name later differs.
                'name'        => self::str($org['name'] ?? null),
            ],
            'tables' => [],
            'relationships' => [],
        ];

        foreach ((array) ($in['tables'] ?? []) as $name => $t) {
            if (! is_string($name) || ! is_array($t)) {
                continue;
            }

            $scope = (array) ($t['scope'] ?? []);
            $type = in_array($scope['type'] ?? null, self::SCOPE_TYPES, true) ? $scope['type'] : null;
            $fields = [];

            foreach (self::FIELD_KEYS as $k) {
                $v = self::str(((array) ($t['fields'] ?? []))[$k] ?? null);

                if ($v !== null) {
                    $fields[$k] = $v;
                }
            }

            $out['tables'][$name] = [
                'enabled'      => ($t['enabled'] ?? true) !== false,
                'domain'       => in_array($t['domain'] ?? null, self::DOMAINS, true) ? $t['domain'] : 'generic',
                'key_columns'  => self::strList($t['key_columns'] ?? []),
                'columns'      => self::strList($t['columns'] ?? []),
                'fields'       => $fields,
                'watermark_column' => self::str($t['watermark_column'] ?? null),
                'scope' => [
                    'type'            => $type,
                    'column'          => self::str($scope['column'] ?? null),
                    'value'           => self::str($scope['value'] ?? null),
                    'value_confirmed' => ($scope['value_confirmed'] ?? false) === true,
                    'parent_table'    => self::str($scope['parent_table'] ?? null),
                    'child_columns'   => self::strList($scope['child_columns'] ?? []),
                    'parent_columns'  => self::strList($scope['parent_columns'] ?? []),
                    'approved'        => ($scope['approved'] ?? false) === true,
                    'note'            => mb_substr((string) ($scope['note'] ?? ''), 0, 300),
                ],
            ];
        }

        ksort($out['tables']);

        foreach ((array) ($in['relationships'] ?? []) as $r) {
            if (! is_array($r)) {
                continue;
            }

            $out['relationships'][] = [
                'child_table'    => self::str($r['child_table'] ?? null),
                'child_columns'  => self::strList($r['child_columns'] ?? []),
                'parent_table'   => self::str($r['parent_table'] ?? null),
                'parent_columns' => self::strList($r['parent_columns'] ?? []),
                'confirmed'      => ($r['confirmed'] ?? false) === true,
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $normalized */
    public static function hash(array $normalized): string
    {
        // Approval binds to the whole normalized mapping, including the
        // organization identifier AND the name recorded when it was chosen.
        return hash_hmac('sha256', json_encode(self::sort($normalized), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '', (string) config('app.key'));
    }

    /** @return array<int, string> names of enabled tables */
    public static function enabledTables(array $mapping): array
    {
        return array_keys(array_filter((array) ($mapping['tables'] ?? []), fn ($t) => ($t['enabled'] ?? false) === true));
    }

    private static function str(mixed $v): ?string
    {
        if (! is_scalar($v)) {
            return null;
        }

        $s = trim((string) $v);

        return $s === '' || strlen($s) > 191 ? null : $s;
    }

    /** @return array<int, string> */
    private static function strList(mixed $v): array
    {
        $out = [];

        foreach ((array) $v as $item) {
            $s = self::str($item);

            if ($s !== null && ! in_array($s, $out, true)) {
                $out[] = $s;
            }
        }

        return array_slice($out, 0, 200);
    }

    private static function sort(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }

        $v = array_map([self::class, 'sort'], $v);

        if (array_keys($v) !== range(0, count($v) - 1)) {
            ksort($v);
        }

        return $v;
    }
}
