# Google Drive connector

Reads ONE Google Drive folder (and sub-folders up to 3 levels, max 2,000 files) with **read-only** access and imports one row per file through the existing ingestion pipeline (`hpbrain_operational_records`, dataset `gdrive_<8hex>_files`). Google Docs and Sheets and plain-text files contribute up to 4,000 characters of text; PDFs and images are listed by name and metadata only.

## One-time setup (operator)
1. Google Cloud console → create a project → enable the **Google Drive API**.
2. OAuth consent screen: add the scope `.../auth/drive.readonly`.
3. Credentials → OAuth client ID → **Web application**. Add the authorized redirect URI shown on the Google Drive screen (default `APP_URL/api/v1/google-drive/callback`).
4. Set on the server: `GOOGLE_DRIVE_CLIENT_ID`, `GOOGLE_DRIVE_CLIENT_SECRET` (optional: `GOOGLE_DRIVE_REDIRECT_URI`, `GOOGLE_DRIVE_FRONTEND_URL`).
5. Run the migration `2026_12_11_000100_google_drive_connector` (one new table, `hpbrain_drive_connections`; additive, `IF NOT EXISTS`).
6. Keep a queue worker running (sync runs as `RunDriveSyncJob`).

Until step 4 is done the screen shows "Setup needed" and nothing can connect.

## Security
- Scope `drive.readonly` only. Nothing in Drive is ever modified.
- The OAuth refresh token is sealed with the application key (Laravel Encrypter) and never returned, logged or placed in a URL. Access tokens are never stored.
- The callback is the only unauthenticated route. It trusts only a signed, expiring (10 min) `state` minted for a logged-in admin, binding the tenant; it returns only a redirect.
- All other routes need `settings.manage`; tenant comes from the verified token. Another tenant's link is "not found".
- Google hosts are fixed constants (no SSRF); folder ids are validated; Google error bodies are never echoed.
- Disconnect revokes the token at Google (best effort) and wipes the stored secret. Imported records stay.

## Limits
- Manual "Sync now" only (no schedule). One Drive account and one folder per organization.
- Files removed or trashed in Drive are not removed from the Brain.
- Only verified with mocked Google responses; a real sign-in needs your OAuth client.
