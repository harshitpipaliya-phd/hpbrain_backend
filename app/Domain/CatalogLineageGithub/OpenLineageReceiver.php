<?php

declare(strict_types=1);

namespace App\Domain\CatalogLineageGithub;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\Microsoft\TextExcerpt;
use App\Repositories\ClgConnectionRepository;
use Illuminate\Support\Facades\Log;

/**
 * Signed public inbound webhook receiver for OpenLineage RunEvents.
 *
 * Follows the exact HMAC verification contract of RestConnector\WebhookReceiver:
 *   X-EB-Timestamp: <unix seconds, within +/- 5 minutes>
 *   X-EB-Signature: sha256=<hex hmac_sha256(secret, "<timestamp>.<raw body>")>
 *
 * Unknown id, non-openlineage service, disabled webhook, missing/invalid signature,
 * and stale timestamp ALL return the identical 401 {"error":"unauthorized"} response.
 * Extracts lineage metadata ONLY (job, run, input/output dataset identifiers and schema
 * field names) — never data row contents.
 */
final class OpenLineageReceiver
{
    /** @var array<int, string> */
    private const EVENT_TYPES = ['START', 'RUNNING', 'COMPLETE', 'ABORT', 'FAIL', 'OTHER'];

    public function __construct(
        private readonly ClgConnectionRepository $connections,
        private readonly CatalogLineageGithubService $service,
    ) {
    }

    /** @return array{0: int, 1: array<string, mixed>} [http status, json body] */
    public function handle(string $connectionId, string $rawBody, ?string $signature, ?string $timestamp): array
    {
        if (strlen($rawBody) > (int) config('brain.clg_connectors.webhook_max_bytes', 1048576)) {
            return [413, ['error' => 'payload_too_large']];
        }

        $row = null;
        $secret = null;

        if ($this->service->ready() && preg_match('/^[0-9a-f-]{36}$/i', $connectionId)) {
            $row = $this->connections->findAnyTenant($connectionId);

            if ($row !== null
                && ($row['service'] ?? '') === ClgRules::SERVICE_OPENLINEAGE
                && ! empty($row['webhook_enabled'])
                && ! empty($row['webhook_secret_encrypted'])
            ) {
                try {
                    $secret = app('encrypter')->decryptString((string) $row['webhook_secret_encrypted']);
                } catch (\Throwable) {
                    $secret = null;
                }
            }
        }

        $ts = (string) $timestamp;
        $skew = (int) config('brain.clg_connectors.webhook_skew_seconds', 300);
        $fresh = preg_match('/^\d{9,12}$/', $ts) === 1 && abs(time() - (int) $ts) <= $skew;
        $given = preg_match('/^sha256=([0-9a-fA-F]{64})$/', (string) $signature, $m) === 1 ? strtolower($m[1]) : '';

        // Always compute HMAC so response timing does not leak whether connectionId exists.
        $expected = hash_hmac('sha256', $ts.'.'.$rawBody, $secret ?? 'unknown-openlineage-connection');

        if ($secret === null || $row === null || ! $fresh || $given === '' || ! hash_equals($expected, $given)) {
            return [401, ['error' => 'unauthorized']];
        }

        $payload = json_decode($rawBody, true, 64);

        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($payload)) {
            return [422, ['error' => 'invalid_payload', 'message' => 'Send a valid OpenLineage RunEvent JSON object or array.']];
        }

        $events = array_is_list($payload) ? $payload : [$payload];
        $maxEvents = 500;

        if ($events === [] || count($events) > $maxEvents) {
            return [422, ['error' => 'invalid_payload', 'message' => 'Send 1 to '.$maxEvents.' OpenLineage RunEvent objects.']];
        }

        $mapped = [];
        $connId = (string) $row['id'];
        $account = (string) ($row['name'] ?? 'openlineage');

        foreach ($events as $event) {
            $parsed = $this->validateAndMapEvent($event, $connId, $account);

            if ($parsed === null) {
                return [422, [
                    'error' => 'invalid_payload',
                    'message' => 'Each OpenLineage RunEvent must include eventType, job (namespace, name), run (runId), inputs (array), and outputs (array).',
                ]];
            }

            $mapped[$parsed['_src_key']] = $parsed;
        }

        try {
            $accepted = $this->service->ingestOpenLineage($row, array_values($mapped));

            return [202, ['accepted' => $accepted]];
        } catch (ConnectorException $e) {
            return [422, ['error' => $e->errorCode, 'message' => $e->getMessage()]];
        } catch (\Throwable $e) {
            Log::error('clg.openlineage_webhook_error', ['exception' => $e::class]);

            return [500, ['error' => 'webhook_error', 'message' => 'The OpenLineage event could not be processed.']];
        }
    }

    /**
     * Validate OpenLineage RunEvent shape and extract strictly lineage metadata (never data rows).
     *
     * @return array<string, string>|null
     */
    private function validateAndMapEvent(mixed $event, string $connId, string $account): ?array
    {
        if (! is_array($event) || array_is_list($event)) {
            return null;
        }

        $eventType = strtoupper(trim((string) ($event['eventType'] ?? '')));

        if ($eventType === '' || ! in_array($eventType, self::EVENT_TYPES, true)) {
            return null;
        }

        $job = $event['job'] ?? null;
        $run = $event['run'] ?? null;
        $inputs = $event['inputs'] ?? null;
        $outputs = $event['outputs'] ?? null;

        if (! is_array($job) || ! is_array($run) || ! is_array($inputs) || ! is_array($outputs)) {
            return null;
        }

        if (! array_is_list($inputs) || ! array_is_list($outputs)) {
            return null;
        }

        $jobNs = trim((string) ($job['namespace'] ?? ''));
        $jobName = trim((string) ($job['name'] ?? ''));
        $runId = trim((string) ($run['runId'] ?? ''));

        if ($jobNs === '' || $jobName === '' || $runId === '') {
            return null;
        }

        $inputMeta = $this->summarizeDatasets($inputs);
        $outputMeta = $this->summarizeDatasets($outputs);

        if ($inputMeta === null || $outputMeta === null) {
            return null;
        }

        $eventTime = is_string($event['eventTime'] ?? null) ? $event['eventTime'] : '';
        $ts = $eventTime !== '' ? strtotime($eventTime) : false;
        $occurredAt = $ts !== false ? gmdate('Y-m-d H:i:s', $ts) : '';
        $excerptMax = (int) config('brain.clg_connectors.excerpt_chars', 4000);

        $jobFqn = $jobNs.'/'.$jobName;
        $summary = sprintf(
            'Job: %s | Run: %s | Event: %s | Inputs: [%s] | Outputs: [%s]',
            $jobFqn,
            $runId,
            $eventType,
            implode(', ', $inputMeta['names']),
            implode(', ', $outputMeta['names']),
        );

        return [
            'event_type' => $eventType,
            'event_time' => $eventTime,
            'job_namespace' => mb_substr($jobNs, 0, 255),
            'job_name' => mb_substr($jobName, 0, 255),
            'run_id' => mb_substr($runId, 0, 128),
            'inputs' => implode(', ', $inputMeta['names']),
            'outputs' => implode(', ', $outputMeta['names']),
            'input_schemas' => $inputMeta['schemas'],
            'output_schemas' => $outputMeta['schemas'],
            'state' => strtolower($eventType),
            'category' => 'openlineage:run_event',
            'owner' => mb_substr($jobNs, 0, 191),
            'text' => TextExcerpt::clip($summary, $excerptMax),
            'occurred_at' => $occurredAt,
            'subject_ref' => mb_substr($jobFqn, 0, 191),
            '_src_connection' => $connId,
            '_src_key' => 'ol:'.sha1($jobNs.'|'.$jobName.'|'.$runId),
            '_src_account' => mb_substr($account, 0, 191),
        ];
    }

    /**
     * Extract only dataset namespace, name, and schema column names (never row data).
     *
     * @param  array<int, mixed>  $datasets
     * @return array{names: array<int, string>, schemas: string}|null
     */
    private function summarizeDatasets(array $datasets): ?array
    {
        $names = [];
        $schemas = [];

        foreach ($datasets as $ds) {
            if (! is_array($ds) || array_is_list($ds)) {
                return null;
            }

            $ns = trim((string) ($ds['namespace'] ?? ''));
            $name = trim((string) ($ds['name'] ?? ''));

            if ($ns === '' || $name === '') {
                return null;
            }

            $fqn = $ns.'/'.$name;
            $names[] = $fqn;

            $fields = $ds['facets']['schema']['fields'] ?? [];
            if (is_array($fields) && $fields !== []) {
                $cols = [];
                foreach (array_slice($fields, 0, 50) as $f) {
                    if (is_array($f) && ! empty($f['name'])) {
                        $cols[] = (string) $f['name'].(! empty($f['type']) ? ':'.$f['type'] : '');
                    }
                }
                if ($cols !== []) {
                    $schemas[] = $fqn.'('.implode(',', $cols).')';
                }
            }
        }

        return [
            'names' => $names,
            'schemas' => TextExcerpt::clip(implode('; ', $schemas), 2000),
        ];
    }
}
