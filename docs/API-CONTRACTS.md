# API Contracts

## Base URL

```
/api/v1
```

## Authentication

All authenticated endpoints require a Bearer access token in the `Authorization` header.

```
Authorization: Bearer <accessToken>
```

The access token is a JWT with claims:
- `sub` — user ID
- `tenantId` — organization ID
- `role` — user role
- `type` — `access`
- `jti` — unique token ID
- `iat` — issued at
- `exp` — expires at

## Standard Responses

### Success

```json
{
  "success": true,
  "message": "Operation completed.",
  "data": {}
}
```

### Error

```json
{
  "success": false,
  "error": "error_code",
  "message": "Human-readable message.",
  "details": {}
}
```

### Error Codes

| Code | HTTP Status | Meaning |
|---|---|---|
| `invalid_credentials` | 401 | Email or password is wrong. |
| `invalid_token` | 401 | Token is missing, expired, or malformed. |
| `wrong_token_type` | 401 | Token is not an access token. |
| `forbidden` | 403 | User lacks required permission. |
| `tenant_mismatch` | 403 | Route tenant does not match token tenant. |
| `validation_failed` | 422 | Request body failed validation. |
| `not_found` | 404 | Resource does not exist. |
| `rate_limit_exceeded` | 429 | Too many requests. |
| `server_error` | 500 | Unexpected server error. |

## Pagination

List endpoints support:

```
?page=1
&perPage=25
&sort=field_name
&direction=asc|desc
&filter[key]=value
&search=query
```

Sort and filter columns are allowlisted per endpoint. Raw frontend column names are never passed to SQL.

## Endpoints

### Authentication

#### POST /auth/login

Login with email and password.

**Request:**
```json
{
  "email": "user@org.com",
  "password": "password"
}
```

**Response 200:**
```json
{
  "success": true,
  "data": {
    "accessToken": "...",
    "refreshToken": "...",
    "user": {
      "id": "1",
      "email": "user@org.com",
      "firstName": "First",
      "lastName": "Last",
      "employeeNo": "EMP001",
      "profileId": "2",
      "role": "tenant_admin"
    },
    "organization": {
      "id": "1",
      "name": "Organization",
      "logo": null
    }
  }
}
```

**Response 401:**
```json
{
  "success": false,
  "error": "invalid_credentials",
  "message": "Incorrect email or password."
}
```

#### POST /auth/refresh

Refresh access token.

**Request:**
```json
{
  "refreshToken": "..."
}
```

**Response 200:**
```json
{
  "success": true,
  "data": {
    "accessToken": "..."
  }
}
```

#### POST /auth/logout

Revoke refresh token.

**Request:**
```json
{
  "refreshToken": "..."
}
```

**Response 200:**
```json
{
  "success": true,
  "data": {
    "ok": true
  }
}
```

#### POST /auth/change-password

Change own password.

**Request:**
```json
{
  "currentPassword": "...",
  "newPassword": "..."
}
```

**Response 200:**
```json
{
  "success": true,
  "data": {
    "ok": true
  }
}
```

### Organizations

#### GET /organizations/{tenantId}

List organizations accessible to the caller.

**Permissions:** `read`

**Response 200:**
```json
{
  "success": true,
  "data": [
    {
      "id": "1",
      "tenantId": "1",
      "name": "Organization",
      "legalName": null,
      "orgCode": "ORG001",
      "industry": null,
      "status": "active",
      "createdBy": "...",
      "createdDate": "...",
      "updatedDate": "..."
    }
  ]
}
```

#### GET /organizations/{tenantId}/{id}

Show a single organization.

**Permissions:** `read`

**Response 200:** Single organization object.

**Response 404:** `organization_not_found`

#### POST /organizations

Create organization.

**Permissions:** `tenant.manage`

**Request:**
```json
{
  "name": "New Org",
  "orgCode": "NEW001",
  "industry": "Technology",
  "legalName": "New Org LLC",
  "logo": "https://..."
}
```

**Response 201:** Created organization object.

#### PATCH /organizations/{tenantId}/{id}

Update organization.

**Permissions:** `update`

**Request:**
```json
{
  "name": "Updated Name",
  "industry": "Healthcare"
}
```

**Response 200:** `{ "ok": true }`

#### POST /organizations/{tenantId}/{id}/archive

Archive organization (soft delete).

**Permissions:** `update`

**Response 200:** `{ "ok": true }`

### Departments

#### GET /departments/{tenantId}

List departments.

**Permissions:** `read`

**Response 200:** Array of department objects.

#### GET /departments/{tenantId}/{id}

Show department.

**Permissions:** `read`

**Response 200:** Department object.

#### POST /departments

Create department.

**Permissions:** `create`

**Request:**
```json
{
  "name": "Engineering",
  "description": "Software engineering",
  "parentId": null,
  "headId": null
}
```

**Response 201:** Created department object.

#### PATCH /departments/{tenantId}/{id}

Update department.

**Permissions:** `update`

**Request:** Partial department object.

**Response 200:** Updated department object.

#### POST /departments/{tenantId}/{id}/archive

Archive department.

**Permissions:** `update`

**Response 200:** `{ "ok": true }`

### People

#### GET /people/{tenantId}

List people.

**Permissions:** `read`

**Response 200:** Array of person objects.

#### GET /people/{tenantId}/search

Search people.

**Permissions:** `read`

**Query:** `?q=search_term`

**Response 200:** Array of person objects.

#### GET /people/{tenantId}/{id}

Show person.

**Permissions:** `read`

**Response 200:** Person object.

#### POST /people

Create person.

**Permissions:** `create`

**Request:** Person object.

**Response 201:** Created person object.

#### PATCH /people/{tenantId}/{id}

Update person.

**Permissions:** `update`

**Request:** Partial person object.

**Response 200:** Updated person object.

#### POST /people/{tenantId}/{id}/archive

Archive person.

**Permissions:** `update`

**Response 200:** `{ "ok": true }`

## Tenant Behavior

Every list, show, create, update, and archive operation is scoped to the authenticated tenant. The tenant ID is taken from the JWT `tenantId` claim. Frontend-supplied tenant IDs in the URL are verified against the token; mismatch returns `403`.

### Legacy import processing route

`POST /imports/{tenantId}/{id}/process` returns `410 import_processing_unavailable`. The legacy route has no persisted source rows or field mapping and cannot safely process a job. It never changes job status or counters. Use the ingestion upload, preview, and commit endpoints for imports.

## Rate Limiting

- `/auth/login`: 10 requests per minute
- `/auth/refresh`: 20 requests per minute

## GET /api/v1/operations/{tenantId}/coverage — `pipeline`

Additive top-level key on the coverage response (all pre-existing keys unchanged). Tenant comes from the JWT; a different `{tenantId}` returns 403 `tenant_mismatch`.

```json
"pipeline": {
  "stages": [
    { "key": "source|connection|mapping|import|storage|intelligence|graph|api",
      "label": "string",
      "status": "ok|attention|broken|pending|unverified|not_configured|not_applicable",
      "summary": "one honest sentence",
      "evidence": [ { "label": "string", "value": "string|number|null", "note": "optional string" } ] }
  ],
  "health": { "healthy": 0, "attention": 0, "broken": 0, "pending": 0, "unverified": 0,
              "notApplicable": 0, "countedStages": 0, "totalStages": 8, "basis": "string" }
}
```

- Stages always appear in the order above. `value: null` means unknown, never zero.
- No percentages. `health` counts stages; `countedStages` excludes `not_applicable`, `unverified` and `not_configured`.
- A stage whose probe throws becomes `unverified` with an evidence row `error` = exception class name only (never the message).
- `connection` reflects registry state only (no live connection test). `intelligence` reports event consumption as `unverified` unless the consumer processed within 24 hours; event `status` is not treated as proof of non-consumption.

## Microsoft 365 connectors — `/api/v1/microsoft/*`

SharePoint and Outlook via Microsoft Graph (read-only, delegated). Full detail: `docs/MICROSOFT-CONNECTORS.md`. Every route needs `settings.manage` and takes the tenant from the token, except the public `GET microsoft/callback`. `{service}` is `sharepoint`, `outlook`, `onedrive` or `teams` (anything else: 404). Errors are `{ "error": "<code>", "message": "<safe text>" }`; codes include `not_configured` 409, `migration_pending` 409, `not_connected` 404, `no_scope` 422, `sync_active` 409, `bad_id` 422, `reauthorize` 401, `rate_limited` 429, `microsoft_unavailable` 502.

| Route | Result |
|---|---|
| `GET microsoft` | `{ ready, configured, credentials: { source: 'app'\|'server'\|null, client_id, directory, can_save }, redirect_uri, services: { sharepoint, outlook, onedrive, teams: each Connection\|null } }` (the secret is never returned) |
| `PUT microsoft/credentials` `{ client_id, client_secret(min 8, no whitespace), directory? }` | same as `GET microsoft`; a changed client id or directory sets existing connections to `reauthorize` |
| `DELETE microsoft/credentials` | same as `GET microsoft` |
| `POST microsoft/{service}/connect` | `{ url }` (Microsoft sign-in; state binds tenant + user + service, 10 min) |
| `GET microsoft/callback` (public) | redirect to the frontend `/?microsoft=connected\|denied\|error&service=<service>` (`&reason=<code>` on error) |
| `GET microsoft/sharepoint/sites?search=` (min 2 chars) | `{ sites: [{ id, name, web_url }] }` |
| `GET microsoft/sharepoint/sites/{siteId}/drives` | `{ drives: [{ id, name, drive_type, web_url }] }` |
| `GET microsoft/sharepoint/drives/{driveId}/folders?parent=` | `{ parent, folders: [{ id, name }] }` (folders only; `parent` defaults to `root`) |
| `PUT microsoft/sharepoint/scope` `{ site_id, site_name, drive_id, drive_name, folder_id?, folder_name?, folder_path? }` | `{ connection }`; drive/folder are verified with Graph and the saved names/path come from Graph |
| `GET microsoft/outlook/folders` | `{ folders: [{ id, name, total }] }` |
| `PUT microsoft/outlook/scope` `{ folder_ids: string[1..10], include_calendar: bool, days_back: 30\|90\|180\|365 }` | `{ connection }` |
| `GET microsoft/onedrive/folders?parent=` | `{ parent, drive: { id, name }, folders: [{ id, name }] }` (the signed-in user's own drive) |
| `PUT microsoft/onedrive/scope` `{ folder_id?, folder_name?, folder_path? }` | `{ connection }`; whole drive when no folder; drive and folder verified with Graph |
| `GET microsoft/teams/channels` | `{ channels: [{ team_id, team_name, channel_id, channel_name }] }` |
| `PUT microsoft/teams/scope` `{ channels: [{ team_id, channel_id }] 1..10, days_back: 30\|90\|180\|365 }` | `{ connection }`; each channel verified with Graph (`ChannelMessage.Read.All` needs admin consent) |
| `POST microsoft/{service}/sync` | 202 `{ connection }` (queues `RunMicrosoftSyncJob`; 422 `no_scope`; 409 `sync_active`) |
| `DELETE microsoft/{service}` | `{ disconnected: true }` (deletes token and delta state; nothing is revoked at Microsoft) |

Ids are limited to `[A-Za-z0-9,._!$=-]`, max 256 characters (422 otherwise).

`Connection` = `{ id, service, account_email, account_name, scope: object|null, status: 'connected'|'syncing'|'reauthorize'|'error', status_message, last_sync_at, last_sync_status, last_sync_message, record_count, created_date }`. `last_sync_message` carries honest notes: skipped private/draft items, "N removed upstream (kept in Brain; removals are not propagated).", "a full resync was done", limit truncation.

<!-- slack-connector:begin -->
## Slack connector — `/api/v1/slack/*`

Public-channel messages via the Slack Web API (read-only bot token). Full detail: `docs/SLACK-CONNECTOR.md`. Every route needs `settings.manage`, takes the tenant from the token and carries no throttle, except the public `GET slack/callback` (`throttle:30,1`, redirects to `<frontend>/?slack=connected|denied|error&service=slack[&reason=<code>]`). One workspace per tenant. Errors are `{ "error", "message" }`.

| Route | Response |
|---|---|
| `GET slack` | `{ ready, configured, credentials: { source: 'app'\|null, client_id, can_save }, redirect_uri, connection: Connection\|null }` (the secret is never returned) |
| `PUT slack/credentials` `{ client_id, client_secret(min 8, no whitespace) }` / `DELETE slack/credentials` | same as `GET slack`; a changed client id sets the connection to `reauthorize` |
| `POST slack/connect` | `{ url }` (409 `not_configured`, `migration_pending`) |
| `GET slack/channels` | `{ channels: [{ id, name, num_members, is_member }] }` (public, non-archived) |
| `PUT slack/scope` `{ channel_ids: [1..20], days_back: 30\|90\|180\|365 }` | `{ connection }` (422 `not_public` for private channels) |
| `POST slack/sync` | 202 `{ connection }` (422 `no_scope`, 409 `sync_active`) |
| `DELETE slack` | `{ disconnected: true }` (best-effort `auth.revoke`, then the row and sealed token are deleted) |

`Connection` has the same 12 fields as the Microsoft one with `service: 'slack'`, `account_email: null`, `account_name` = workspace name and `scope: { channel_ids, channel_names, days_back }`.

<!-- slack-connector:end -->

<!-- google-workspace-connectors:begin -->
## Gmail and Google Calendar — `/api/v1/google-workspace/*`

Read-only, delegated. Full detail: `docs/GOOGLE-WORKSPACE-CONNECTORS.md`. Uses the organization's Google app keys saved via `PUT google-drive/credentials`. Every route needs `settings.manage` and takes the tenant from the token, except the public `GET google-workspace/callback`. `{service}` is `gmail` or `calendar` (else 404). Errors are `{ "error": "<code>", "message": "<safe text>" }`: `not_configured` 409, `migration_pending` 409, `not_connected` 404, `no_scope` 422, `bad_scope` 422, `sync_active` 409, `reauthorize` 401, `rate_limited` 429, `google_unavailable` 502.

| Route | Response |
|---|---|
| `GET google-workspace` | `{ ready, configured, credentials: { source: 'app'\|'server'\|null, client_id }, redirect_uri, services: { gmail, calendar: each Connection\|null } }` |
| `POST google-workspace/{service}/connect` | `{ url }` (Google sign-in; state binds tenant + user + service, 10 min) |
| `GET google-workspace/callback` (public) | redirect to `/?gws=connected\|denied\|error&service=<service>` (`&reason=<code>` on error) |
| `GET google-workspace/gmail/labels` | `{ labels: [{ id, name, type }] }` (DRAFT, SPAM, TRASH not offered) |
| `PUT google-workspace/gmail/scope` `{ label_ids[1..10], days_back: 30\|90\|180\|365 }` | `{ connection }`; scope `{ label_ids, label_names, days_back }`; resets the cursor |
| `GET google-workspace/calendar/calendars` | `{ calendars: [{ id, name, primary }] }` |
| `PUT google-workspace/calendar/scope` `{ calendar_ids[1..5], days_back }` | `{ connection }`; scope `{ calendar_ids, calendar_names, days_back }` |
| `POST google-workspace/{service}/sync` | 202 `{ connection }` (409 `sync_active` if one is running) |
| `DELETE google-workspace/{service}` | `{ disconnected: true }` (nothing is revoked at Google; token and cursor are deleted) |

`Connection` has the same 12 fields as the Microsoft one: `id, service, account_email, account_name, scope, status (connected|syncing|reauthorize|error), status_message, last_sync_at, last_sync_status, last_sync_message, record_count, created_date`.
<!-- google-workspace-connectors:end -->

<!-- rest-connector:start -->
## REST API connector + webhook — `/api/v1/rest-connections*`, `/api/v1/webhooks/rest/{id}`

Read-only generic REST source. Full detail: `docs/REST-CONNECTOR.md`. Token routes need `settings.manage` (tenant from the token; foreign ids 404): `GET|POST rest-connections`, `GET|PUT|DELETE rest-connections/{id}`, `POST rest-connections/{id}/test` -> `{ ok, status, sample[3], detected_fields[] }`, `POST rest-connections/{id}/sync` (202), `POST rest-connections/{id}/webhook/rotate`. Secrets are never returned; `webhook: { url, secret }` is returned once on create/enable/rotate. Public `POST webhooks/rest/{id}` (HMAC `X-EB-Signature: sha256=hex(hmac(secret, "<X-EB-Timestamp>.<body>"))`, 5-minute window) -> 202 `{ accepted }` or a uniform 401. 409 `migration_pending` until the migration is run.
<!-- rest-connector:end -->

<!-- storage-connectors:begin -->
## Storage connectors — `/api/v1/storage-connections*`

Read-only Amazon S3 (`service: 's3'`) and Local File System (`service: 'localfs'`). Full detail: `docs/STORAGE-CONNECTORS.md`. Every route requires `permission:settings.manage` and derives the tenant from the verified JWT (foreign ids return `404`; `409 migration_pending` until the migration runs).

| Route | Response |
|---|---|
| `GET storage-connections` (`?service=s3\|localfs`) | `{ connections: StorageConnection[] }` |
| `GET storage-connections/roots` | `{ roots: [{ name, exists, readable, available }] }` |
| `POST storage-connections` | 201 `{ connection }` (`secret_access_key` is write-only; `localfs` verifies `subpath` and `realpath` containment under allow-listed root) |
| `GET storage-connections/{id}` | `{ connection }` |
| `PUT storage-connections/{id}` | `{ connection }` (omitting `secret_access_key` keeps the stored sealed key) |
| `DELETE storage-connections/{id}` | `{ deleted: true }` |
| `POST storage-connections/{id}/test` | `{ ok, status?, object_count_in_page? \| file_count_in_sample?, skipped_symlinks?, sample: [...] }` |
| `POST storage-connections/{id}/sync` | 202 `{ connection }` (atomic claim; 409 `sync_active` if already running within 30 min) |
<!-- storage-connectors:end -->

<!-- atlassian-notion-connectors:begin -->
## Notion, Confluence Cloud & Jira Cloud — `/api/v1/notion/*`, `/api/v1/atlassian/*`

Read-only knowledge and issue connectors. Full detail: `docs/ATLASSIAN-NOTION-CONNECTORS.md`. Every authenticated route requires `settings.manage` and takes the tenant from the verified JWT (no `{tenantId}` in routes, no `throttle:`). Public `GET atlassian/callback` (`throttle:30,1`) trusts only the encrypted expiring OAuth `state` and redirects to `<frontend>/?atlassian=connected|denied|error&service=confluence|jira[&reason=<code>]`.

| Route | Response |
|---|---|
| `GET notion` | `{ ready, configured, credentials: { source: 'app'\|null, can_save }, connection: NotionConnection\|null }` |
| `PUT notion/credentials` `{ token }` | tests token via `/v1/users/me`, seals with app key, returns `GET notion` shape |
| `DELETE notion/credentials` | clears sealed token and sets status `reauthorize` |
| `GET notion/pages?query=` | `{ pages: [{ id, object: 'page'\|'database', title, url, last_edited_time, parent_type }] }` |
| `PUT notion/scope` `{ items: [{ id, type: 'page'\|'database' }] 1..20 }` | `{ connection }` |
| `POST notion/sync` | 202 `{ connection }` (422 `no_scope`, 409 `sync_active`) |
| `DELETE notion` | `{ disconnected: true }` |
| `GET atlassian` | `{ ready, configured, credentials: { source: 'app'\|null, client_id, can_save }, redirect_uri, services: { confluence, jira } }` |
| `PUT atlassian/credentials` / `DELETE atlassian/credentials` | saves or clears shared Atlassian OAuth app keys |
| `POST atlassian/{service}/connect` | `{ url }` (`confluence` or `jira`) |
| `GET atlassian/callback` (public, `throttle:30,1`) | redirects to `<frontend>/?atlassian=connected\|denied\|error&service=confluence\|jira` |
| `GET atlassian/confluence/sites` & `spaces?site_id=` & `PUT atlassian/confluence/scope` | site & space discovery + scope (`space_ids[1..10]`) |
| `GET atlassian/jira/sites` & `projects?site_id=` & `PUT atlassian/jira/scope` | site & project discovery + scope (`project_keys[1..10]`) |
| `POST atlassian/{service}/sync` & `DELETE atlassian/{service}` | queue sync (`202`) or disconnect |
<!-- atlassian-notion-connectors:end -->

<!-- crm-connectors:begin -->
## CRM Connectors (Salesforce, HubSpot, Zoho CRM) — `/api/v1/crm*`

Read-only, privacy-first CRM ingestion (`salesforce`, `hubspot`, `zohocrm`). Full detail: `docs/CRM-CONNECTORS.md`. Every authenticated route requires `permission:settings.manage` and takes the tenant from the verified JWT (no throttle). Public `GET crm/callback` (`throttle:30,1`) redirects to `<frontend>/?crm=connected|denied|error&service=salesforce|hubspot|zohocrm[&reason=<code>]`.

| Route | Response |
|---|---|
| `GET crm` | `{ ready, redirect_uri, services: { salesforce, hubspot, zohocrm } }` |
| `PUT crm/{service}/credentials` / `DELETE crm/{service}/credentials` | saves/clears write-only client id + secret (+ Salesforce `env`, Zoho `dc`) |
| `POST crm/{service}/connect` | `{ url }` |
| `GET crm/callback` (public) | OAuth callback redirect |
| `PUT crm/{service}/scope` `{ objects: string[], days_back: 30\|90\|180\|365 }` | `{ connection }` |
| `POST crm/{service}/sync` / `DELETE crm/{service}` | queue sync (`202`) or disconnect |
<!-- crm-connectors:end -->

<!-- enterprise-systems-connectors:begin -->
## Enterprise System Connectors (`sap`, `odoo`, `servicenow`) — `/api/v1/enterprise-systems/{service}*`

All endpoints require `permission:settings.manage` and derive tenant from the verified JWT (`sap`, `odoo`, `servicenow`, else `404`; `409 migration_pending` until migration runs). Full detail: `docs/ENTERPRISE-SYSTEM-CONNECTORS.md`.

- `GET enterprise-systems/{service}` -> `{ connections: EnterpriseConnection[] }`
- `POST enterprise-systems/{service}` / `PUT enterprise-systems/{service}/{id}` / `DELETE enterprise-systems/{service}/{id}`
- `POST enterprise-systems/{service}/{id}/test` -> `{ ok, status, sample, ... }`
- `GET enterprise-systems/{service}/{id}/discover` -> entity sets / safe models / safe tables
- `POST enterprise-systems/{service}/{id}/sync` -> `202 { connection, run: { id } }`
<!-- enterprise-systems-connectors:end -->

<!-- hr-identity-connectors:begin -->
## HR & Identity Connectors (`workday`, `darwinbox`, `okta`, `entra`) — `/api/v1/hr-identity*`

Full detail: `docs/HR-IDENTITY-CONNECTORS.md`. Privacy-first workforce & directory fields only; secrets sealed at rest.

- `GET hr-identity` (`permission:settings.manage`) -> `{ ready, services: { workday, darwinbox, okta, entra }, entra: { configured, credentials, redirect_uri, scopes } }`
- `PUT hr-identity/{service}` / `DELETE hr-identity/{service}` / `POST hr-identity/{service}/test` / `POST hr-identity/{service}/sync` (`202`)
- `POST hr-identity/entra/connect` -> `{ url }`
- `GET hr-identity/entra/callback` (public, `throttle:30,1`) -> redirects to `/?hr=connected|denied|error&service=entra`
<!-- hr-identity-connectors:end -->

<!-- analytics-connectors:begin -->
## Analytics Connectors (`snowflake`, `bigquery`, `powerbi`, `tableau`) — `/api/v1/analytics-connectors*`

Full detail: `docs/ANALYTICS-CONNECTORS.md`.

- `GET analytics-connectors/summary` (`permission:settings.manage`) -> `{ ready, connections }`
- `GET|POST analytics-connectors/{service}`, `PUT|DELETE analytics-connectors/{service}/{id}`, `POST analytics-connectors/{service}/{id}/test`, `GET analytics-connectors/{service}/{id}/discover`, `POST analytics-connectors/{service}/{id}/sync` (`202`)
- `POST analytics-connectors/powerbi/connect` -> `{ url, connection }`
- `GET analytics-connectors/powerbi/callback` (public, `throttle:30,1`) -> redirects to `/?analytics=connected|denied|error&service=powerbi`
<!-- analytics-connectors:end -->

<!-- catalog-lineage-github-connectors:start -->
## Catalog, Lineage & GitHub connectors — `/api/v1/clg-connections*`, `/api/v1/webhooks/openlineage/{connectionId}`

Read-only metadata connectors for Atlan, OpenMetadata, dbt Cloud, OpenLineage, and GitHub. Full detail: `docs/CATALOG-LINEAGE-GITHUB-CONNECTORS.md`. Token routes need `settings.manage` (`GET|POST clg-connections`, `GET|PUT|DELETE clg-connections/{id}`, `POST clg-connections/{id}/test`, `POST clg-connections/{id}/discover`, `GET clg-connections/{id}/repos`, `POST clg-connections/{id}/sync`, `POST clg-connections/{id}/webhook/rotate`). Public `POST webhooks/openlineage/{connectionId}` (`throttle:120,1`, HMAC `X-EB-Signature: sha256=hex(hmac(secret, "<X-EB-Timestamp>.<body>"))`, 5-minute replay window, 1 MB cap) -> 202 `{ accepted }` or uniform `401 {"error":"unauthorized"}`.
<!-- catalog-lineage-github-connectors:end -->

<!-- external-intelligence-connectors:begin -->
## External Intelligence connectors — `/api/v1/external-intel/*`

Read-only external intelligence connectors (`gsearch`, `gnews`, `worldbank`, `datagovin`, `mca` via `data.gov.in`, `rbi`, `sebi`). Full detail: `docs/EXTERNAL-INTELLIGENCE-CONNECTORS.md`. Fixed upstream hosts only (no HTML scraping).

- `GET external-intel/worldbank/indicators?search=` -> `{ indicators }`
- `GET external-intel/{service}` / `PUT external-intel/{service}` / `DELETE external-intel/{service}/credentials` / `POST external-intel/{service}/sync` (`202`) / `DELETE external-intel/{service}`
<!-- external-intelligence-connectors:end -->

<!-- graph-intelligence:start -->
## Universal Graph Intelligence API — `/api/v1/graph-intelligence/{tenantId}/*`

Cross-product (K-12, G2G, EB), 5-capability contract (`graph.search`, `graph.traverse`, `entity.resolve`,
`evidence.retrieve`, `recommend`), each a thin wrapper over an existing engine — no new graph logic here.
Full detail: `docs/GRAPH-INTELLIGENCE-API.md`. Canonical contract (response shape, decided semantics):
`next_lms_erp/docs/intelligence-api/openapi.yaml` + `mapping.md` §11. Gated `jwt.cross_product` (the same
middleware the quarantine/ingest bridge above uses) + `tenant` + `permission:read` (`entities/resolve`
needs `permission:update`, `recommend` needs `permission:create` — unreachable by a bare service JWT,
since `Role::SERVICE` never grants `create`).

- `POST graph-intelligence/{tenantId}/search` / `.../traverse` / `.../evidence` / `.../recommend`
- `POST graph-intelligence/{tenantId}/entities/resolve`
<!-- graph-intelligence:end -->
