# Group 5: HR & Identity Connectors

Enterprise Brain includes four read-only, privacy-first HR and Identity connectors:

1. **Workday** (`catalog_id: 'workday'`, `sourceType: 'workday'`)
2. **Darwinbox** (`catalog_id: 'darwinbox'`, `sourceType: 'darwinbox'`)
3. **Okta** (`catalog_id: 'okta'`, `sourceType: 'okta'`)
4. **Microsoft Entra ID** (`catalog_id: 'entra'`, `sourceType: 'entra'`)

---

## Privacy-First Design & "Data We Never Read"

Because these connectors integrate with workforce and identity directories, they enforce **strict minimal field extraction** at both query time and ingestion mapping time.

### Data We Never Read

The following categories are **never requested, previewed, mapped, logged, or ingested**:

- **Personal contact PII**: personal or work email addresses (`mail`, `email`, `userPrincipalName`), phone numbers (`mobilePhone`, `businessPhones`, `homePhone`, `telephone`), home/street addresses, postal codes
- **Government & national identifiers**: SSN, Social Security Numbers, Aadhaar, PAN, TIN, Tax IDs, passport numbers, driver's license numbers
- **Compensation & financial data**: salary, base pay, wages, bonuses, CTC, stipends, bank account numbers, IBAN, routing numbers
- **Authentication & recovery secrets**: passwords, passcodes, PINs, API tokens, secret keys, recovery questions/answers, MFA seeds
- **Sensitive personal/HR attributes**: date of birth (`dob`), marital status, religion, ethnicity, gender, emergency contacts, medical/health records

### Minimal Fields Allowed

Only organizational directory and workforce structure fields are ingested:

| Canonical Field | Workday | Darwinbox | Okta | Microsoft Entra ID |
|---|---|---|---|---|
| `worker_id` | Mapped `worker_id` | Mapped `employee_id` | `id` | `id` |
| `display_name` | Mapped `name` | Mapped `name` | `profile.displayName` / group `profile.name` | `displayName` |
| `department` | Mapped `department` | Mapped `department` | `profile.department` | `department` |
| `job_title` | Mapped `job_title` | Mapped `designation` | `profile.title` | `jobTitle` |
| `location` | Mapped `location` | Mapped `location` | — | — |
| `status` | Mapped `status` | Mapped `status` | `status` | `accountEnabled` |
| `hire_date` / `last_login` | Mapped `hire_date` | Mapped `date_of_joining` | `lastLogin` | — |

---

## Connector Specifications

### 1. Workday (`workday`)

- **URL & SSRF Protection**: Tenant-supplied Workday REST / RaaS custom-report URL must use `https://`, must contain no URL credentials or fragments, and its host **must match** `*.workday.com` or `*.myworkday.com`. All DNS lookups are verified via `NetworkGuard::assertAllowed()` and IP-pinned via `CURLOPT_RESOLVE`. Redirects are refused.
- **Authentication**: Basic authentication (ISU username + sealed password) or sealed Bearer token.
- **Column Mapping**: Testing/previewing (`POST /api/v1/hr-identity/workday/test`) returns safe report column names (excluding PII-named columns) so the administrator maps columns strictly to the 7 allowed fields (`worker_id`, `name`, `department`, `job_title`, `location`, `status`, `hire_date`). Unmapped columns and any PII columns are dropped.

### 2. Darwinbox (`darwinbox`)

- **URL & SSRF Protection**: Tenant-supplied base URL must use `https://`, with host matching `*.darwinbox.in` or `*.darwinbox.com`, validated via `NetworkGuard::assertAllowed()` + `CURLOPT_RESOLVE` IP pinning.
- **Hard-Coded Read-Only Endpoint**: `POST` requests are **allowed ONLY to the hard-coded read-only employee-master endpoint (`/masterapi/employee`)** inside `DarwinboxClient`. No write endpoints or arbitrary POST paths exist.
- **Credentials**: API key and dataset/secret key are sealed together at rest using Laravel's `encrypter` (`app('encrypter')->encryptString(...)`) and are never returned by any API endpoint.
- **Column Mapping**: Strictly maps only `employee_id`, `name`, `department`, `designation`, `location`, `status`, and `date_of_joining`.

### 3. Okta (`okta`)

- **URL & SSRF Protection**: Organization URL must match `https://<org>.(okta.com|oktapreview.com|okta-emea.com)` with no path, query, fragment, or URL userinfo, validated via `NetworkGuard::assertAllowed()` + `CURLOPT_RESOLVE` IP pinning.
- **Authentication**: Read-only SSWS API token (`Authorization: SSWS <token>`), sealed at rest.
- **Endpoints & Minimal Projection**:
  - `GET /api/v1/users`: projects **only** `id`, `status`, `profile.displayName`, `profile.department`, `profile.title`, and `lastLogin`. Fields such as `email`, `mobilePhone`, `login`, `credentials`, and `recovery_question` are discarded immediately.
  - `GET /api/v1/groups?limit=200&expand=stats`: projects **only** `id`, `profile.name`, and member count.
- **Pagination Guard**: RFC 5988 `Link: <...>; rel="next"` URLs are validated so that `scheme === https`, no userinfo is present, port is `443`, and **`next` host strictly equals the configured Okta org host**.

### 4. Microsoft Entra ID (`entra`)

- **Independent Integration**: Implemented independently in `App\Domain\HrIdentity\EntraService` and `EntraClient` without modifying `App\Domain\Microsoft\*` or `MicrosoftController`.
- **Two Credential Options**:
  1. **Reuse existing Microsoft 365 app settings**: If the `hpbrain_ms_settings` table exists (checked via `Schema::hasTable('hpbrain_ms_settings')`) and contains an Entra app registration for the tenant, `EntraService` automatically reuses that Client ID, sealed Client Secret, and directory without requiring re-entry.
  2. **Save Entra app credentials directly**: Administrators can configure or override `client_id`, `client_secret`, and `directory` directly on the Entra connector via `PUT /api/v1/hr-identity/entra` (stored sealed per tenant in `hpbrain_hr_connections`).
- **OAuth Flow & Callback**:
  - Initiated by `POST /api/v1/hr-identity/entra/connect` using an encrypted, expiring state token binding `tenant_id` and `actor_id`.
  - Dedicated public callback `GET /api/v1/hr-identity/entra/callback` (`throttle:30,1`), redirecting back to `/?hr=connected|denied|error&service=entra`.
- **Delegated Read Scopes & Admin Consent**:
  - Requests fixed scopes: `offline_access User.Read.All Group.Read.All Directory.Read.All`.
  - **Admin consent requirement**: Reading tenant-wide user and group directories (`User.Read.All`, `Group.Read.All`, `Directory.Read.All`) requires an Entra ID Global Administrator / Privileged Role Administrator to grant **Admin Consent** for the registered application in Azure Portal / Entra Admin Center.
- **Fixed Hosts & Explicit `$select`**:
  - Requests are restricted strictly to `login.microsoftonline.com` and `graph.microsoft.com` (including `@odata.nextLink` pagination validation).
  - Queries strictly:
    - `/v1.0/users?$select=id,displayName,department,jobTitle,accountEnabled`
    - `/v1.0/groups?$select=id,displayName`
  - Never requests `mail`, `mobilePhone`, `businessPhones`, or `userPrincipalName`.

---

## Security & Operational Guarantees

- **Tenant Isolation**: Every authenticated route requires `permission:settings.manage` and extracts `tenant_id` exclusively from the verified JWT via `$this->tenantId($request)`. All queries use `HrIdentityConnectionRepository` extending `BaseRepository` (`$this->scoped($tenantId)`).
- **Encryption at Rest**: All passwords, bearer tokens, Darwinbox API/dataset keys, Okta SSWS tokens, Entra client secrets/refresh tokens, and incremental sync checkpoints are sealed per tenant with `app('encrypter')->encryptString(...)`.
- **Migration Safety**: `ready()` checks `Schema::hasTable('hpbrain_hr_connections')`; missing tables degrade cleanly to `ready: false` on `GET /api/v1/hr-identity` and HTTP `409` (`migration_pending`) on mutations/tests/syncs.
- **Atomic Sync Claim & Throttling**: `claimSync()` prevents concurrent syncs per `(tenant_id, service)` (stale locks expire after 30 minutes). HTTP `429` / `503` responses honour `Retry-After` via an injectable sleeper.
- **Idempotent Ingestion**: Records flow through `HrIdentitySource` (`DataSource`) → `IngestionBatch` → `IngestionService` with `measure_optional: true` and `sync_mode: 'upsert'`, keyed by `worker:<id>`, `user:<id>`, or `group:<id>`.
