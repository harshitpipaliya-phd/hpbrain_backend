# Enterprise System Connectors (SAP OData, Odoo, ServiceNow)

Read-only, tenant-isolated connectors for customer-hosted enterprise systems:

- **SAP OData (`sap`)**: Connects to SAP Gateway / S/4HANA OData v2 & v4 endpoints using Basic auth or an API key header. Discovers entity sets from `$metadata` using XXE-hardened `DOMDocument` (`LIBXML_NONET`, rejecting `DOCTYPE`/`ENTITY`), strips password/secret/token-like columns, supports `$top`/`$skip` paging and incremental `$filter` delta syncs using a selected modified-date property.
- **Odoo (`odoo`)**: Connects to Odoo JSON-RPC (`/jsonrpc`) using database name, username, and API key. Uses read-only `common.authenticate` and `object.execute_kw(..., 'search_read', ...)` strictly against an allow-listed model set (`res.partner`, `crm.lead`, `sale.order`, `project.task`, `hr.employee` directory fields only, `account.move` header fields only) with `write_date` incremental syncs.
- **ServiceNow (`servicenow`)**: Connects to `*.service-now.com` instances (unless `brain.enterprise_systems.allow_custom_servicenow_hosts` permits custom hosts) via `GET /api/now/table/{table}` restricted to a fixed safe table allow-list (`incident`, `change_request`, `problem`, `sys_user` directory fields only, `cmdb_ci`), restricted `sysparm_fields`, `sysparm_limit`/`sysparm_offset` paging, and `sysparm_query=sys_updated_on>{checkpoint}`.

## Security & Operational Guardrails

- **Tenant Isolation**: Every repository query is scoped to `$this->tenantId($request)` from the verified JWT. Credentials are encrypted per tenant via `app('encrypter')->encryptString(...)` and never returned or logged.
- **SSRF Protection**: Base URLs must be `https://` with no userinfo, query string, or fragment. Every test, discovery, and sync re-validates the destination through `NetworkGuard::assertAllowed()` and pins the resolved IP via `CURLOPT_RESOLVE`, with `allow_redirects => false`.
- **Caps & Locks**: Responses are capped at 5 MB (`max_response_bytes`), syncs are capped at 50 pages / 10,000 records (`max_pages` / `max_records_per_sync`), `429`/`503` responses honor `Retry-After` via an injectable sleeper, and sync claims are atomic (stale after 30 minutes).
- **Pipeline**: Extracted records flow through `EnterpriseSystemSource` -> `IngestionBatch` -> `IngestionService` (`upsert`, `measure_optional`).

## Configuration (`config/brain.php` -> `enterprise_systems`)

- `allow_custom_servicenow_hosts`: `false` (or `true` / array of allowed custom hostnames)
- `timeout_seconds`: `15`
- `max_response_bytes`: `5242880` (5 MB)
- `max_pages`: `50`
- `max_records_per_sync`: `10000`
- `page_size`: `200`

## API Routes (`permission:settings.manage`)

- `GET /api/v1/enterprise-systems/{service}`
- `POST /api/v1/enterprise-systems/{service}`
- `PUT /api/v1/enterprise-systems/{service}/{id}`
- `DELETE /api/v1/enterprise-systems/{service}/{id}`
- `POST /api/v1/enterprise-systems/{service}/{id}/test`
- `GET /api/v1/enterprise-systems/{service}/{id}/discover`
- `POST /api/v1/enterprise-systems/{service}/{id}/sync`
