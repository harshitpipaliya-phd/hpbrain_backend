# Storage Connectors — Amazon S3 and Local File System

Read-only document ingestion connectors (`sourceType` `'s3'` and `'localfs'`). Many connections per organization.

- **Backend**: `app/Domain/Storage/*`, `app/Domain/Ingestion/Sources/S3Source.php`, `app/Domain/Ingestion/Sources/LocalFsSource.php`, `app/Jobs/RunStorageSyncJob.php`, `app/Http/Controllers/Api/StorageConnectorController.php`, `app/Repositories/StorageConnectionRepository.php`.
- **Migration**: `database/migrations/2026_12_18_010000_storage_connectors.php` creates `hpbrain_storage_connections` (guarded with `Schema::hasTable` / `CREATE TABLE IF NOT EXISTS`). Never run migrations from application code.
- **Records**: Land in `hpbrain_operational_records` via `IngestionService` (datasets `s3_<8hex>_files` and `localfs_<8hex>_files`, `measure_optional: true`, `sync_mode: 'upsert'`).

## Amazon S3 (`service: 's3'`, `catalog_id: 's3'`)
- **Inputs**: `name`, `bucket`, `region`, optional `prefix`, optional custom `endpoint` (HTTPS only), `access_key_id`, `secret_access_key` (write-only, sealed with `app('encrypter')->encryptString(...)`, never returned or logged).
- **AWS Signature V4**: Implemented directly in `App\Domain\Storage\AwsSigV4` using PHP `hash_hmac('sha256', ...)` for `ListObjectsV2` and `GetObject`.
- **Security**:
  - Custom endpoints must use `https://`, must have no userinfo/query/fragment, must pass `NetworkGuard::assertAllowed()`, and pin the validated IP via `CURLOPT_RESOLVE`.
  - Standard endpoints use `https://s3.<region>.amazonaws.com` with strictly validated `region` and `bucket`.
  - Redirects are never followed (`allow_redirects => false`).
  - `ListObjectsV2` XML rejects `<!DOCTYPE`/`<!ENTITY` declarations and parses with `LIBXML_NONET`.
  - `429` / `503` responses honor `Retry-After` using an injectable sleeper.
- **Indexing & Incremental Sync**:
  - Text-like files (`txt, md, csv, json, html, xml, log`, `<= 2 MB`) are fetched via `GetObject` and bounded via `TextExcerpt`.
  - PDF, Office, binary, and oversized (`> 2 MB`) files are indexed by metadata only (`text = ''`).
  - Capped at `config('brain.storage.max_objects', 2000)` objects per sync; truncated syncs do not advance `sync_state_encrypted`.
  - Incremental checkpoint tracks `(LastModified, ETag)` per key so unchanged objects are skipped on subsequent syncs.

## Local File System (`service: 'localfs'`, `catalog_id: 'localfs'`)
- **Admin Allow-list**: Only directories configured in `config('brain.local_fs.roots')` (default `[storage_path('app/connectors/local')]`) are accessible. `GET storage-connections/roots` exposes only root names and availability flags, never full server filesystem paths.
- **Security (`LocalFsGuard`)**:
  - Rejects path traversal (`..`, `.`), null bytes, control characters, leading `/`, backslashes (`\`), Windows drive letters (`C:`), and UNC paths (`\\`).
  - Verifies `realpath()` containment inside the allowed root on the chosen folder AND on every directory and file before reading. Escaping symlinks are blocked/skipped.
- **Indexing & Incremental Sync**:
  - Same text-like (`<= 2 MB`) vs metadata-only policy, object cap, and `TextExcerpt` clipping.
  - Incremental checkpoint tracks `(mtime, size)` per relative path.

## Routes (`/api/v1/storage-connections*`)
All routes require `permission:settings.manage` and derive tenant from the verified JWT (`$this->tenantId($request)`). Foreign connection IDs return `404`. Until the migration is run, connection endpoints return HTTP `409` `migration_pending`.

- `GET storage-connections` (optional `?service=s3|localfs`)
- `GET storage-connections/roots`
- `POST storage-connections`
- `GET storage-connections/{id}`
- `PUT storage-connections/{id}`
- `DELETE storage-connections/{id}`
- `POST storage-connections/{id}/test`
- `POST storage-connections/{id}/sync` (HTTP `202`, atomic sync claim `409 sync_active` if already running within 30 min)
