# Gmail and Google Calendar connectors

Read-only. Two services, `gmail` and `calendar`, one connection each per organization. Messages and events become operational records through the existing ingestion path (source types `gmail`, `google_calendar`; upsert, so re-syncs never duplicate).

## Setup
- **Google app keys are reused.** The OAuth client id and secret are the organization's existing ones from the Google Drive connector (`hpbrain_drive_settings`, entered via `PUT /google-drive/credentials`), else the server-wide `GOOGLE_DRIVE_CLIENT_ID/SECRET`. `GET /google-workspace` reports `configured` and `credentials.source`; the secret is never returned. Without keys, `connect` answers 409 `not_configured` and the screen shows the keys form (saved through the Drive endpoint).
- In the Google Cloud project: enable the **Gmail API** and **Google Calendar API**, and add `redirect_uri` (default `<app>/api/v1/google-workspace/callback`, shown by `GET /google-workspace`) to the OAuth client's authorized redirect URIs. Changing the keys through the Drive screen is existing Drive behaviour; existing Gmail/Calendar sign-ins then fail with `reauthorize` or `credentials_rejected` and need reconnecting.
- Run `database/migrations/2026_12_17_000100_google_workspace_connectors.php`: creates `hpbrain_gws_connections` only. Until then every route answers 409 `migration_pending` and `GET` reports `ready: false`.

## Scopes and sign-in
`gmail.readonly` / `calendar.readonly` plus `openid email`, `access_type=offline`, `prompt=consent`. The encrypted state binds tenant + user + service and expires in 10 minutes; the public callback trusts nothing else and redirects to `/?gws=connected|denied|error&service=<service>[&reason=<code>]`. Only the refresh token is stored, sealed with the application key; access tokens live in memory for one run.

## Sync
- **Gmail**: `messages.list` per chosen label with `q=newer_than:<days>d`, then `format=full` per message. Kept: sender, subject, date, chosen labels, snippet/text excerpt (text/plain parts only; HTML stripped only if there is no plain text; max 4000 chars), link `https://mail.google.com/mail/u/0/#all/<id>`. Never read or stored: attachments, recipients. Drafts, spam and trash are skipped and counted. Incremental via `history.list` from the stored `historyId` (taken before listing); a 404 (expired history) restarts in full and the sync message says so.
- **Calendar**: `events.list` (`singleEvents`, `showDeleted`) per chosen calendar, window `days_back` ago to 30 days ahead, then `syncToken` incrementals; 410 restarts that calendar in full. A calendar is also re-read in full when its window ends within 7 days. Private/confidential and cancelled events are skipped and counted. Attendees are not stored.
- Changing labels, calendars or `days_back` discards the cursor. Hitting the message (2000) / event (1000) limit saves no cursor.
- **Removals are not propagated**: items deleted, trashed or cancelled upstream stay in the Brain and are reported ("N removed upstream").
- 429/503 (and 403 rate-limit) are retried up to 3 times honouring `Retry-After` (30 s each, 60 s total); one token refresh on 401; `invalid_grant` marks the connection `reauthorize`.
- Hosts are fixed (`accounts.google.com`, `oauth2.googleapis.com`, `gmail.googleapis.com`, `www.googleapis.com`). Google paginates with opaque tokens, which are charset/length-checked before use; no server-supplied URL is ever requested.

## Disconnect
Deletes the row, sealed refresh token and cursor. **No revoke call is made**: revoking a Google refresh token ends the app's grant for that Google user, which would also break the Drive connector on the same app. Remove access at myaccount.google.com if needed. Imported records stay.

## API
See `docs/API-CONTRACTS.md` ("Gmail and Google Calendar"). All routes need `settings.manage`; connect/sync/browse routes carry no throttle (shared per-user counter); the public callback is `throttle:30,1`.
