# Slack connector

Imports messages from the **public channels an administrator ticks** into the Brain as operational records
(`source_type` `slack`, dataset `slack_<8hex>_messages`, source key `slack:<connection id>`). Read-only. One
Slack workspace per tenant. Code: `app/Domain/Slack/*`, `app/Domain/Ingestion/Sources/SlackSource.php`,
`app/Jobs/RunSlackSyncJob.php`, `app/Http/Controllers/Api/SlackController.php`. Migration (not executed by the
authors, run it deliberately): `database/migrations/2026_12_17_000300_slack_connector.php`.

## Setup (done once per organization, in the app)

1. At api.slack.com/apps create an app **From scratch** in the workspace.
2. **OAuth & Permissions** -> add the **Redirect URL** shown in Enterprise Connect
   (`<api>/api/v1/slack/callback`), exactly.
3. Under **Bot Token Scopes** add `channels:read` and `channels:history` (nothing else is required).
   Optional: `users:read` (and add it to `brain.slack.scopes` / `SLACK_SCOPES`) so author ids become names;
   without it names stay as Slack user ids and the sync says so.
4. Paste the **Client ID** and **Client Secret** (Basic Information) into Enterprise Connect. The secret is
   sealed with the application key and never returned by any endpoint. There is no `.env` credential.
5. Press **Add to Slack**, approve, then tick the channels and a time window, then **Sync now**.

**The app must be a member of each channel it reads.** In Slack, open the channel and `/invite @YourApp`
(the channel list shows "bot not a member" for those). A channel the app is not in is skipped and counted, not
a failure. **Private channels, DMs and group DMs are out of scope**; asking for one is rejected (`not_public`).
No files or attachments are read.

## What is stored per message

channel id + name, author id + name (if resolvable), `ts` converted to ISO UTC, thread ts, kind
(`message`|`reply`), a deep link `https://slack.com/app_redirect?team=<T>&channel=<C>&message_ts=<ts>`
(OAuth does not return the workspace domain, so a `<team>.slack.com/archives/...` link cannot be built without
an extra scope; the app_redirect link opens the message in Slack), and the text as bounded plain text
(`<@U123>` -> `@name`, `<#C1|dev>` -> `#dev`, `<url|label>` -> `label (url)`, `&amp;`-style entities decoded,
max `brain.slack.text_excerpt_chars` = 4000). Natural key: `msg:<channel>:<ts>`.

Skipped and counted in `last_sync_message`: join/leave/topic/system subtypes, bot messages, deleted
(tombstone), messages with no text.

## Sync semantics

- Initial run reads `days_back` (30/90/180/365). The cursor is the newest `ts` per channel, kept in
  `sync_state_encrypted` (sealed). Changing the channel set or window discards it (full re-read).
- Each later run reads from `cursor - brain.slack.edit_window_seconds` (default 24 h), so edits made in that
  window are **re-upserted** by natural key (no duplicates). **Edits older than the window are not seen.**
- Threads: `conversations.replies` is called only for a parent with `reply_count > 0` that is new, or has a reply
  newer than the cursor; at most `brain.slack.max_threads` (100) per run, 5 pages each. New replies to a thread
  whose parent is outside the read window are not seen.
- **Deletions are not observable incrementally** (Slack has no change feed on this API) and are **not removed
  from the Brain**. The sync message says so every time.
- Limits: `brain.slack.max_messages` (5000) per run; reaching it is reported and the cursor is not advanced.
  `users.info` lookups are cached per run and capped (`max_user_lookups` 200).
- Overlap is refused (atomic claim, 409 `sync_active`; a crashed run is reclaimable after 30 min).
- Slack rate limits: 429 is retried at most 3 times honouring `Retry-After` (each wait capped at 60 s, total
  120 s). Note that Slack applies much tighter `conversations.history` limits to non-Marketplace apps that are
  commercially distributed; an internal, customer-created app is unaffected. A throttled run is marked
  retryable and does not mark the connection broken.

## Token handling

The bot token (`xoxb-`) is sealed as JSON `{access, refresh, expires-at}`. If token rotation is on in the Slack
app, the client refreshes once on expiry (or `token_expired`) and re-seals the new pair. `invalid_auth`,
`token_revoked`, `account_inactive` -> connection status `reauthorize`. Changing or removing the Slack app
credentials also marks it `reauthorize`. Disconnect calls `auth.revoke` best-effort (failure ignored), then
deletes the row (token and cursors with it). Imported records stay.

## API (all under `/api/v1`, tenant from the verified token, permission `settings.manage`, no throttle)

| Method | Path | Result |
|---|---|---|
| GET | `slack` | `{ready, configured, credentials:{source:'app'\|null, client_id, can_save}, redirect_uri, connection}` |
| PUT | `slack/credentials` | `{client_id, client_secret}` -> same state (secret min 8, no whitespace) |
| DELETE | `slack/credentials` | same state |
| POST | `slack/connect` | `{url}` (409 `not_configured` / `migration_pending`) |
| GET | `slack/callback` | public, `throttle:30,1`; redirects to `<frontend>/?slack=connected\|denied\|error&service=slack[&reason=<code>]` |
| GET | `slack/channels` | `{channels:[{id,name,num_members,is_member}]}` public, non-archived |
| PUT | `slack/scope` | `{channel_ids:[1..20 public ids], days_back:30\|90\|180\|365}` -> `{connection}` |
| POST | `slack/sync` | 202 `{connection}`; 422 `no_scope`; 409 `sync_active` |
| DELETE | `slack` | `{disconnected:true}` |

`connection` = `{id, service:'slack', account_email:null, account_name:<workspace>, scope:{channel_ids,
channel_names, days_back}|null, status: connected|syncing|reauthorize|error, status_message, last_sync_at,
last_sync_status, last_sync_message, record_count, created_date}`. Errors: `{error, message}` with codes
`not_configured, migration_pending, not_connected, no_scope, sync_active, reauthorize, missing_scope,
not_public, not_found, not_in_channel, rate_limited, slack_unavailable, bad_state, credentials_rejected`.
