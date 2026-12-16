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

SharePoint and Outlook via Microsoft Graph (read-only, delegated). Full detail: `docs/MICROSOFT-CONNECTORS.md`. Every route needs `settings.manage` and takes the tenant from the token, except the public `GET microsoft/callback`. `{service}` is `sharepoint` or `outlook` (anything else: 404). Errors are `{ "error": "<code>", "message": "<safe text>" }`; codes include `not_configured` 409, `migration_pending` 409, `not_connected` 404, `no_scope` 422, `sync_active` 409, `bad_id` 422, `reauthorize` 401, `rate_limited` 429, `microsoft_unavailable` 502.

| Route | Result |
|---|---|
| `GET microsoft` | `{ ready, configured, credentials: { source: 'app'\|'server'\|null, client_id, directory, can_save }, redirect_uri, services: { sharepoint: Connection\|null, outlook: Connection\|null } }` (the secret is never returned) |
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
| `POST microsoft/{service}/sync` | 202 `{ connection }` (queues `RunMicrosoftSyncJob`; 422 `no_scope`; 409 `sync_active`) |
| `DELETE microsoft/{service}` | `{ disconnected: true }` (deletes token and delta state; nothing is revoked at Microsoft) |

Ids are limited to `[A-Za-z0-9,._!$=-]`, max 256 characters (422 otherwise).

`Connection` = `{ id, service, account_email, account_name, scope: object|null, status: 'connected'|'syncing'|'reauthorize'|'error', status_message, last_sync_at, last_sync_status, last_sync_message, record_count, created_date }`. `last_sync_message` carries honest notes: skipped private/draft items, "N removed upstream (kept in Brain; removals are not propagated).", "a full resync was done", limit truncation.
