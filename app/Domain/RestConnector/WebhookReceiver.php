<?php

declare(strict_types=1);

namespace App\Domain\RestConnector;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Repositories\RestConnectionRepository;
use Illuminate\Support\Facades\Log;

/**
 * Public inbound webhook. The caller is authenticated ONLY by an HMAC-SHA256 signature
 * made with the connection's webhook secret:
 *
 *   X-EB-Timestamp: <unix seconds, within +/- 5 minutes>
 *   X-EB-Signature: sha256=<hex hmac_sha256(secret, "<timestamp>.<raw body>")>
 *
 * The timestamp is part of the signed string, so a captured request cannot be replayed with
 * a fresh timestamp. Unknown id, disabled webhook, missing/invalid signature and stale
 * timestamp are ALL the same 401 response, so ids cannot be enumerated. The tenant comes from
 * the connection row; nothing in the payload can choose it. Deliveries are idempotent (upsert
 * by id field), so a replay inside the window changes nothing.
 */
final class WebhookReceiver
{
    public function __construct(private readonly RestConnectionRepository $connections, private readonly RestConnectorService $service)
    {
    }

    /** @return array{0: int, 1: array<string, mixed>} [http status, json body] */
    public function handle(string $connectionId, string $rawBody, ?string $signature, ?string $timestamp): array
    {
        if (strlen($rawBody) > (int) config('brain.rest_connector.webhook_max_bytes', 1048576)) {
            return [413, ['error' => 'payload_too_large']];
        }

        $row = null;
        $secret = null;

        if ($this->service->ready() && preg_match('/^[0-9a-f-]{36}$/i', $connectionId)) {
            $row = $this->connections->findAnyTenant($connectionId);

            if ($row !== null && ! empty($row['webhook_enabled']) && ! empty($row['webhook_secret_encrypted'])) {
                try {
                    $secret = app('encrypter')->decryptString((string) $row['webhook_secret_encrypted']);
                } catch (\Throwable) {
                    $secret = null;
                }
            }
        }

        $ts = (string) $timestamp;
        $fresh = preg_match('/^\d{9,12}$/', $ts) === 1 && abs(time() - (int) $ts) <= (int) config('brain.rest_connector.webhook_skew_seconds', 300);
        $given = preg_match('/^sha256=([0-9a-fA-F]{64})$/', (string) $signature, $m) === 1 ? strtolower($m[1]) : '';
        // The HMAC is computed even when the id is unknown, so response time does not reveal which ids exist.
        $expected = hash_hmac('sha256', $ts.'.'.$rawBody, $secret ?? 'unknown-connection');

        if ($secret === null || $row === null || ! $fresh || $given === '' || ! hash_equals($expected, $given)) {
            return [401, ['error' => 'unauthorized']];
        }

        $payload = json_decode($rawBody, true, 32);
        $records = is_array($payload) ? (array_is_list($payload) ? $payload : [$payload]) : [];
        $max = (int) config('brain.rest_connector.webhook_max_records', 1000);

        if ($records === [] || count($records) > $max || array_filter($records, fn ($r) => ! is_array($r) || ($r !== [] && array_is_list($r))) !== []) {
            return [422, ['error' => 'invalid_payload', 'message' => 'Send a JSON object, or an array of 1-'.$max.' JSON objects.']];
        }

        try {
            return [202, ['accepted' => $this->service->ingestWebhook($row, $records)]];
        } catch (ConnectorException $e) {
            return [422, ['error' => $e->errorCode, 'message' => $e->getMessage()]];
        } catch (\Throwable $e) {
            Log::error('rest_connector.webhook_error', ['exception' => $e::class]);

            return [500, ['error' => 'webhook_error', 'message' => 'The delivery could not be processed.']];
        }
    }
}
