# Generic REST API connector and inbound webhook

Read-only. Many connections per organization. Code: `app/Domain/RestConnector/*`, `app/Domain/Ingestion/Sources/RestSource.php` (sourceType `rest_api`), `app/Jobs/RunRestSyncJob.php`, `RestConnectorController`. Tables (migration `2026_12_17_000400_rest_connector.php`, never run by code): `hpbrain_rest_connections`, `hpbrain_rest_sync_runs`. Records land in `hpbrain_operational_records` through `IngestionService` (dataset `rest_<8hex>_records`, source key `rest:<connectionId>`, natural key `rest:<id value>`, upsert).

## Security model
- **https only**, no userinfo, no query/fragment in the base URL. Request path must start with a single `/` (no `..`, `?`, `#`, backslash).
- **Host guard: the SQL connector's `NetworkGuard`** (not a second one). The host is resolved, every address must be public (private/loopback/link-local/metadata refused unless the operator allowlists via `brain.db_connector.allowed_*`; link-local/metadata never), and the connection is pinned to the validated IP (`CURLOPT_RESOLVE`). Re-checked on every test and sync. Ports in `brain.db_connector.blocked_ports` (incl. 80) are refused.
- **Redirects are not followed** (a 3xx is an error), 15 s timeout, 5 MB response cap (aborted in flight and re-checked), 50 pages, 10,000 records per sync, GET only.
- Credential sealed with the app key (`auth_secret_encrypted`), injected server-side per request, never returned/logged. Header name `^[A-Za-z0-9-]+$` and not a reserved header (Host, Content-Length, Cookie, X-Forwarded-*, X-EB-*, ...). Transport error text is never shown.
- A sync cut short by a cap says so in `last_sync_message` and does NOT advance the checkpoint.

## Routes (token, `settings.manage`, tenant from the token; other tenants' ids are 404)
`GET rest-connections`, `POST rest-connections`, `GET|PUT|DELETE rest-connections/{id}`, `POST rest-connections/{id}/test`, `POST rest-connections/{id}/sync` (202), `POST rest-connections/{id}/webhook/rotate`. Validation errors are Laravel 422 `{errors: {field: [..]}}`; connector errors `{error, message}` (`migration_pending` 409, `not_found` 404, `sync_active` 409, `no_field_map` 422).

Input: `name, base_url, auth_type (none|bearer|api_key_header|basic), auth_secret (write-only; basic = "user:pass"), auth_header_name, request_path, query_params{}, records_path, id_field, updated_field, since_param, pagination_type (none|page|offset|cursor), pagination_params {page_param,size_param,offset_param,limit_param,cursor_param,next_cursor_path,page_size,start}, field_map {source_field: column} (max 40), webhook_enabled`. PUT merges over the stored values (omit `auth_secret` to keep it).

`test` makes ONE real request and returns `{ok, status, sample: [3 mapped records, values <= 200 chars], detected_fields[], record_count_in_page}`; failures are `{ok:false, error, message, status}` (HTTP 200).

Create/update/rotate return `{connection, webhook?: {url, secret, shown_once}}`; `webhook` appears only when a secret was just issued. The connection view never contains a secret.

## Sync
Full pull with upsert by `id_field` (no duplicates). With `updated_field`, the max value is the checkpoint, sent as `since_param` next time. Only mapped fields are stored (whitelist); values cut at 4,000 chars; nested values JSON-encoded.

## Webhook: `POST /api/v1/webhooks/rest/{connectionId}` (public, throttle 120/min)
Headers: `X-EB-Timestamp: <unix seconds>` (within +/- 5 min) and `X-EB-Signature: sha256=<hex>` where hex = HMAC-SHA256(secret, `"<timestamp>.<raw body>"`). The timestamp is inside the signed string so a captured request cannot be re-dated. Body: one JSON object or an array of up to 1,000 (max 1 MB, else 413). Unknown id, disabled webhook, bad/missing signature, stale timestamp: identical `401 {"error":"unauthorized"}`. Success `202 {"accepted": n}`. Tenant is the connection row's. Replays inside the window are harmless (idempotent upsert). The secret is shown once (create, enable, rotate); rotate invalidates the old one immediately.

## Limits / not done
No write methods, OAuth flows, redirects, scheduled syncs, or webhook delivery log. Operator: run the migration before use (until then the API answers 409 `migration_pending`).
