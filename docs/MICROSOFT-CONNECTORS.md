# Microsoft 365 connectors (SharePoint, Outlook, OneDrive, Teams)

Four connectors (the OneDrive and Teams sections are at the end) on Microsoft Graph, both **read-only** and delegated (the signed-in admin's own access):

- **SharePoint** reads ONE document library (optionally one folder in it) and imports one row per file into `hpbrain_operational_records`, dataset `sharepoint_<8hex>_files`.
- **Outlook** reads up to 10 chosen mail folders and, optionally, the calendar, one row per message/event, dataset `outlook_<8hex>_items`.

Both go through the existing ingestion pipeline (preview, field map, upsert on a natural key). An organization links at most one SharePoint and one Outlook connection; each has its own scope, cursor and dataset. Sync is manual ("Sync now"); there is no schedule.

## One-time setup (organization admin)
1. Microsoft Entra admin center, App registrations, **New registration**. Supported account types: single tenant (or "multiple organizations" if you use `organizations`).
2. Platform **Web**, redirect URI = the address shown on the Microsoft screen in Enterprise Connect (default `APP_URL/api/v1/microsoft/callback`). It must match byte for byte.
3. API permissions, Microsoft Graph, **Delegated** only:
   - SharePoint: `User.Read`, `Sites.Read.All`, `Files.Read.All`
   - Outlook: `User.Read`, `Mail.Read`, `Calendars.Read`
   - (`offline_access` is requested automatically so a refresh token is issued.)
4. `Sites.Read.All` and `Files.Read.All` normally need **admin consent**: click "Grant admin consent" for the directory, or the sign-in ends in "denied" for non-admin users. `Mail.Read` / `Calendars.Read` can usually be consented by the user.
5. Certificates and secrets, **New client secret**; copy the secret value (shown once).
6. In Enterprise Connect, Microsoft, enter the Application (client) ID, the secret, and the **directory**: a tenant GUID, a domain (`contoso.onmicrosoft.com`), or `common` / `organizations` / `consumers` (default `organizations`). Nothing is stored in `.env`; the secret is sealed with the application key. (Optional server-wide fallback: `brain.microsoft.*` in `config/brain.php`; blank by default.)
7. Run the migration `2026_12_16_000100_microsoft_connectors` (two new tables, `hpbrain_ms_settings`, `hpbrain_ms_connections`; additive, `IF NOT EXISTS`). Until it runs the screen reports "ready: false" and nothing can connect.
8. Keep a queue worker running (sync runs as `RunMicrosoftSyncJob`).

Changing the client id or directory marks existing connections "reauthorize"; removing the credentials does the same.

## What is read
**SharePoint**: file name, type, size, modified time, web link, folder path, and a text excerpt (up to 4,000 characters) for text-like files only: `txt, md, csv, json, html/htm` (tags stripped), `xml, log`, at most 2 MB each. Word, Excel, PowerPoint, PDF and images are listed by name and details only: their content is **not** read (no Office or PDF parsing). Up to 2,000 files per sync.

**Outlook**: subject, sender (name and address), received time, folder, web link and a bounded plain-text excerpt (4,000 characters). Events: subject, organizer, start (UTC), location, end, preview, link. Up to 2,000 messages and 1,000 events per sync.
- Messages marked **private or confidential**, and **drafts**, are skipped and only counted in the sync message. Private events and cancelled events are skipped and counted too. (Items imported before they were marked private stay.)
- **No attachments and no recipient lists** are read or stored.
- Mail window: `days_back` 30, 90, 180 or 365 days on the first read. Calendar window: `days_back` back to 30 days ahead.

## How change tracking works
Each source stores Graph **delta links** (sealed, in `hpbrain_ms_connections.delta_state_encrypted`), so later syncs read only what changed. A link is saved only after a clean, complete write.
- SharePoint reads the drive delta from the drive root and filters by folder. Graph often omits the parent path in delta results, so folder membership is tracked by folder ids (kept in the cursor) and the path prefix is also used whenever Graph sends it. `folder_path` on a row is therefore filled only when Graph supplies it and is otherwise empty.
- Outlook keeps one delta link per folder plus one for the calendar. If `days_back` or the folder set changes, all saved state is discarded and everything is read again. The calendar window is fixed inside its delta link, so the calendar is re-read in full once that window ends within 7 days.
- If Graph answers **410 Gone** the saved link is discarded and a full resync is done; this is stated in the connection's last sync message.
- Re-syncing never duplicates: every item has a natural key (`item:<id>`, `msg:<id>`, `evt:<id>`) and is upserted.

## Security
- Read-only delegated scopes only, requested per service (incremental consent). Nothing in Microsoft 365 is ever modified or sent.
- The OAuth refresh token, the client secret and the delta links are sealed with the application key (Laravel Encrypter) and never returned, logged or placed in a URL we create. Access tokens are never stored; Microsoft's rotated refresh token replaces the stored one.
- The callback is the only unauthenticated route. It trusts only an encrypted, expiring (10 min) `state` that binds tenant + user + service, and it only redirects to the app (`?microsoft=connected|denied|error&service=<service>`, plus `&reason=<code>` on error).
- All other routes need `settings.manage`; the tenant always comes from the verified token. Another tenant's connection is "not found"; ids in a request body never select a connection.
- Hosts are fixed (`login.microsoftonline.com`, `graph.microsoft.com`). Pagination and delta links from Graph are followed only if they are `https://graph.microsoft.com`. A file-download redirect is followed only to Microsoft file hosts (`*.sharepoint.com`, `*.svc.ms`, `*.1drv.com`, ...) and WITHOUT the access token. Graph ids are validated against `[A-Za-z0-9,._!$=-]`, max 256.
- Errors shown to users are fixed messages; Microsoft's response bodies are never echoed.
- Throttling: 429/503 are retried at most 3 times honouring `Retry-After` (each wait at most 30 s, total at most 60 s), then the sync fails as retryable.

## Disconnect
`DELETE microsoft/{service}` deletes the stored refresh token, delta state and the connection row. Microsoft has no revoke call for a single refresh token that an app can use on its own, so **nothing is sent to Microsoft**; the token stays valid there until it expires or the user/admin removes the app's access (Entra ID, Enterprise applications, or the user's "My apps" permissions page). Imported records stay in the Brain. Signing in again creates a new connection, which writes to a new dataset.

## NOT supported
- Removals: items deleted in Microsoft 365 are only **counted** ("N removed upstream (kept in Brain; removals are not propagated)"); the Brain keeps them. Likewise items that became private later.
- Content of Word, Excel, PowerPoint, PDF and images; attachments; recipients; shared mailboxes; archive mailboxes; Teams chats; OneDrive personal files; sovereign clouds (GCC High, China, Germany).
- Application (app-only) permissions and per-item permission checks: everything the signing-in account can read in the chosen scope is imported.
- Scheduled syncs, and more than one account per service per organization.
- Only verified against mocked Graph responses; a real sign-in needs your Entra app.

---

## OneDrive and Teams (added later; same app, same tables)

Both reuse the organization's Entra app, the `hpbrain_ms_connections` table (its `service` column is a plain string, so no schema change and no new migration is needed) and every rule above (sealed tokens and cursors, 429/401/410/invalid_grant handling, removals counted not propagated, tenant isolation). Add the new delegated permissions to the same app registration.

### OneDrive (`service = onedrive`)
- Delegated scopes: `offline_access User.Read Files.Read.All`. No `Sites.*`.
- Root is the signed-in user's own drive (`/me/drive`). The drive id is read from Graph when the scope is saved, never from the request. Scope = whole drive, or one folder (verified with Graph; its name and path come from Graph).
- Same reader as SharePoint: delta from the drive root, folder filter by folder ids kept in the sealed cursor (plus the path prefix when Graph sends it), text excerpt only for text-like files up to 2 MB, download redirects only to Microsoft file hosts without the token, at most 2,000 files per sync. Dataset `onedrive_<8hex>_files`, keys `item:<id>`.
- Routes: `GET microsoft/onedrive/folders?parent=` returns `{ parent, drive, folders }`; `PUT microsoft/onedrive/scope { folder_id?, folder_name?, folder_path? }`.

### Microsoft Teams (`service = teams`)
- Delegated scopes: `offline_access User.Read Team.ReadBasic.All Channel.ReadBasic.All ChannelMessage.Read.All`.
- **`ChannelMessage.Read.All` needs ADMINISTRATOR consent.** A Microsoft 365 admin must click "Grant admin consent" for the directory; without it sign-in is refused or message reads return 403.
- **Not included in this version: chats (1:1, group), direct messages, meeting transcripts, files, attachments, reactions.** Channel messages and replies only.
- Scope: up to 10 channels across the teams the user belongs to (`GET microsoft/teams/channels`), plus `days_back` 30, 90, 180 or 365. `PUT microsoft/teams/scope { channels: [{ team_id, channel_id }], days_back }`; each channel is verified with Graph using the user's token and the saved names come from Graph.
- Sync: per-channel message delta (`/teams/{id}/channels/{id}/messages/delta`, first read filtered to the window). If Graph offers no delta for a channel, the channel is listed newest-first back to the window and the newest modified time is remembered (`since`) for the next run. Replies are fetched only for threads whose parent was new or changed in that round, for at most `brain.microsoft.max_thread_fetches` (100) threads per sync and 50 replies per thread; the sync message says when that limit cut it short.
- Skipped and only counted: system event messages and deleted messages. Stored per message: sender display name and user id, created/modified time, team and channel name, web link, excerpt (HTML stripped, at most 4,000 characters). Dataset `teams_<8hex>_messages`, keys `tm:<channel>:<message>`. Up to 2,000 messages per sync.
- Changing the channels or `days_back` discards the saved cursor (full re-read).
- Verified only against mocked Graph responses; whether a given tenant exposes message delta for channels is unverified.
