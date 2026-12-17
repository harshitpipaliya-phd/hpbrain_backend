# Catalog, Lineage & Code Connectors (Group 7)

Group 7 adds read-only metadata and engineering-activity connectors stored in `hpbrain_clg_connections`:

1. **Data Catalog** (`catalog_id: 'catalog'`): **Atlan** (`atlan`) & **OpenMetadata** (`openmetadata`)
2. **Data Lineage** (`catalog_id: 'lineage'`): **dbt Cloud** (`dbt`) & **OpenLineage** (`openlineage`)
3. **Code & Engineering** (`catalog_id: 'github'`): **GitHub** (`github`)

## Security & Isolation Guarantees

- **Tenant scoping**: Every authenticated route resolves the tenant strictly from the verified JWT (`$this->tenantId($request)`). Foreign connection IDs return `404`.
- **RBAC**: Authenticated routes require `permission:settings.manage`.
- **Secret sealing**: API tokens, bot JWTs, dbt service tokens, GitHub PATs, and OpenLineage webhook secrets are encrypted with `app('encrypter')->encryptString(...)` and never returned in responses or logged.
- **SSRF & IP pinning**: All outbound requests flow through `ClgHttpClient` + `NetworkGuard::assertAllowed()` with `CURLOPT_RESOLVE` IP pinning and redirects disabled (`allow_redirects => false`).
  - **Atlan**: Tenant URL must strictly match `https://<tenant>.atlan.com`.
  - **OpenMetadata**: User-supplied HTTPS URL validated via `NetworkGuard` + IP pinning.
  - **dbt Cloud**: URL must match `https://cloud.getdbt.com` or `https://*.getdbt.com`.
  - **GitHub**: Defaults to `https://api.github.com` (or optional validated GHES HTTPS URL). Pagination `Link` header `next` URLs are validated to match the API host and port.
- **Metadata only**: None of these connectors read warehouse table rows, clone repositories, or read arbitrary source code files.
- **OpenLineage webhook**: Public `POST /api/v1/webhooks/openlineage/{connectionId}` (`throttle:120,1`) verifies HMAC-SHA256 over `"<X-EB-Timestamp>.<raw body>"` in `X-EB-Signature: sha256=...` within a ±5-minute replay window and a 1 MB payload cap. Unknown IDs, disabled webhooks, bad signatures, and stale timestamps all return an identical `401 {"error":"unauthorized"}`.

## Endpoints

- `GET /api/v1/clg-connections` (optional `?service=...` or `?group=catalog|lineage|github`)
- `POST /api/v1/clg-connections`
- `GET /api/v1/clg-connections/{id}`
- `PUT /api/v1/clg-connections/{id}`
- `DELETE /api/v1/clg-connections/{id}`
- `POST /api/v1/clg-connections/{id}/test`
- `POST /api/v1/clg-connections/{id}/discover`
- `GET /api/v1/clg-connections/{id}/repos`
- `POST /api/v1/clg-connections/{id}/sync` (returns `202`, atomic sync claim)
- `POST /api/v1/clg-connections/{id}/webhook/rotate` (returns one-time webhook secret)
- `POST /api/v1/webhooks/openlineage/{connectionId}` (public signed receiver)
