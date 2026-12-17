<?php

declare(strict_types=1);

namespace App\Domain\CatalogLineageGithub;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\Microsoft\TextExcerpt;

/**
 * Read-only OpenMetadata adapter.
 *
 * User-supplied HTTPS URL validated via NetworkGuard + IP pinning, authenticated with
 * a bot JWT (Bearer). Lists tables, dashboards, and pipelines with owners, tags,
 * column counts, and descriptions via /api/v1/* using `after` cursor paging.
 * Metadata only — never reads table row data.
 */
final class OpenMetadataAdapter
{
    public function __construct(private readonly ClgHttpClient $http)
    {
    }

    /**
     * @param  array<string, mixed>  $conn
     * @return array<string, mixed>
     */
    public function test(array $conn, string $jwt): array
    {
        $base = $this->baseUrl($conn);
        $res = $this->http->request(
            'GET',
            $base.'/api/v1/tables',
            ['Authorization' => 'Bearer '.$jwt],
            null,
            ['limit' => 5, 'fields' => 'owners,tags,columns'],
        );

        $data = is_array($res['data'] ?? null) ? $res['data'] : [];
        $items = is_array($data['data'] ?? null) ? $data['data'] : [];

        return [
            'ok' => true,
            'status' => $res['status'],
            'total_found' => (int) ($data['paging']['total'] ?? count($items)),
            'sample' => array_map(fn (array $item) => $this->mapEntity('tables', $item, (string) $conn['id'], $base), array_slice($items, 0, 3)),
        ];
    }

    /**
     * @param  array<string, mixed>  $conn
     * @param  array<string, mixed>|null  $checkpoint
     * @return array{rows: array<int, array<string, string>>, checkpoint: ?array<string, mixed>, truncated: bool, notes: array<int, string>}
     */
    public function fetch(array $conn, string $jwt, ?array $checkpoint): array
    {
        $base = $this->baseUrl($conn);
        $cfg = (array) ($conn['config_json'] ?? []);
        $types = array_values(array_intersect(
            ClgRules::OPENMETADATA_ENTITIES,
            array_map('strval', (array) ($cfg['entity_types'] ?? ClgRules::OPENMETADATA_ENTITIES)),
        ));

        if ($types === []) {
            $types = ClgRules::OPENMETADATA_ENTITIES;
        }

        $maxPages = (int) config('brain.clg_connectors.max_pages', 50);
        $maxRecords = (int) config('brain.clg_connectors.max_records_per_sync', 10000);
        $sinceMs = isset($checkpoint['last_updated_ms']) ? (int) $checkpoint['last_updated_ms'] : null;

        $rows = [];
        $seen = [];
        $highestMs = $sinceMs;
        $truncated = false;
        $notes = [];
        $totalPages = 0;

        foreach ($types as $entityType) {
            $after = null;

            while ($totalPages < $maxPages) {
                $query = [
                    'limit' => 50,
                    'fields' => $entityType === 'tables' ? 'owners,tags,columns' : 'owners,tags',
                ];

                if ($after !== null && $after !== '') {
                    $query['after'] = $after;
                }

                $res = $this->http->request(
                    'GET',
                    $base.'/api/v1/'.$entityType,
                    ['Authorization' => 'Bearer '.$jwt],
                    null,
                    $query,
                );

                $totalPages++;
                $payload = is_array($res['data'] ?? null) ? $res['data'] : [];
                $items = is_array($payload['data'] ?? null) ? $payload['data'] : [];

                foreach ($items as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $updatedAt = $item['updatedAt'] ?? null;

                    if (is_numeric($updatedAt) && (int) $updatedAt > ($highestMs ?? 0)) {
                        $highestMs = (int) $updatedAt;
                    }

                    if ($sinceMs !== null && is_numeric($updatedAt) && (int) $updatedAt < $sinceMs) {
                        continue;
                    }

                    $row = $this->mapEntity($entityType, $item, (string) $conn['id'], $base);

                    if (count($rows) >= $maxRecords && ! isset($seen[$row['_src_key']])) {
                        $truncated = true;
                        $notes[] = 'Stopped at the limit of '.number_format($maxRecords).' metadata records.';
                        break 3;
                    }

                    $seen[$row['_src_key']] = true;
                    $rows[$row['_src_key']] = $row;
                }

                $next = $payload['paging']['after'] ?? null;

                if (! is_string($next) || $next === '' || $next === $after || $items === []) {
                    break;
                }

                $after = $next;
            }
        }

        if ($totalPages >= $maxPages && ! $truncated) {
            $truncated = true;
            $notes[] = 'Stopped after '.$maxPages.' pages across OpenMetadata endpoints.';
        }

        $nextCp = $highestMs !== null ? ['last_updated_ms' => $highestMs] : $checkpoint;

        return [
            'rows' => array_values($rows),
            'checkpoint' => $truncated ? $checkpoint : $nextCp,
            'truncated' => $truncated,
            'notes' => $notes,
        ];
    }

    /** @param array<string, mixed> $conn */
    private function baseUrl(array $conn): string
    {
        $url = ClgRules::normalizedBaseUrl(ClgRules::SERVICE_OPENMETADATA, (string) ($conn['base_url'] ?? ''));

        if ($url === null || ($err = ClgRules::validateOpenMetadataUrl($url)) !== null) {
            throw new ConnectorException('clg_bad_url', $err ?? 'Invalid OpenMetadata URL.');
        }

        return rtrim($url, '/');
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, string>
     */
    private function mapEntity(string $entityType, array $item, string $connId, string $base): array
    {
        $id = (string) ($item['id'] ?? '');
        $fqn = (string) ($item['fullyQualifiedName'] ?? $id);
        $name = (string) ($item['displayName'] ?? $item['name'] ?? $fqn ?: $id);

        $owners = [];
        foreach ((array) ($item['owners'] ?? (! empty($item['owner']) ? [$item['owner']] : [])) as $o) {
            if (is_array($o)) {
                $label = (string) ($o['displayName'] ?? $o['name'] ?? '');
                if ($label !== '') {
                    $owners[] = $label;
                }
            }
        }

        $tags = [];
        foreach ((array) ($item['tags'] ?? []) as $t) {
            if (is_array($t) && ! empty($t['tagFQN'])) {
                $tags[] = (string) $t['tagFQN'];
            }
        }

        $colCount = is_array($item['columns'] ?? null) ? (string) count($item['columns']) : '';
        $desc = (string) ($item['description'] ?? '');
        $excerptMax = (int) config('brain.clg_connectors.excerpt_chars', 4000);
        $updatedAt = $item['updatedAt'] ?? null;
        $occurredAt = is_numeric($updatedAt) ? gmdate('Y-m-d H:i:s', (int) floor(((float) $updatedAt) / 1000)) : '';

        return [
            'entity_id' => $id !== '' ? $id : $fqn,
            'entity_type' => $entityType,
            'name' => mb_substr($name, 0, 255),
            'qualified_name' => mb_substr($fqn, 0, 500),
            'service_name' => (string) ($item['service']['name'] ?? $item['serviceType'] ?? ''),
            'column_count' => $colCount,
            'owners' => implode(', ', array_unique($owners)),
            'owner' => mb_substr((string) ($owners[0] ?? ''), 0, 191),
            'state' => ! empty($item['deleted']) ? 'deleted' : 'active',
            'category' => 'openmetadata:'.$entityType,
            'tags' => implode(', ', array_unique($tags)),
            'text' => TextExcerpt::clip($desc, $excerptMax),
            'occurred_at' => $occurredAt,
            'subject_ref' => mb_substr($fqn !== '' ? $fqn : $name, 0, 191),
            '_src_connection' => $connId,
            '_src_key' => 'om:'.$entityType.':'.($id !== '' ? $id : sha1($fqn)),
            '_src_account' => (string) (parse_url($base, PHP_URL_HOST) ?: 'openmetadata'),
        ];
    }
}
