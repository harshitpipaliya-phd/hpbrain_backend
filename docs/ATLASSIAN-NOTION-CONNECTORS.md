# Notion, Confluence Cloud & Jira Cloud Connectors

Read-only enterprise knowledge and engineering connectors (`sourceType`: `notion`, `confluence`, `jira`).

## Tables (`2026_12_18_020000_atlassian_notion_connectors.php`)

- `hpbrain_atlassian_settings`: per-tenant Atlassian OAuth 2.0 (3LO) `client_id` and encrypted `client_secret_encrypted` shared by Confluence Cloud and Jira Cloud.
- `hpbrain_atlassian_connections`: per-`(tenant_id, service)` (`'confluence'|'jira'`) connection row holding `cloud_id`, `site_url`, sealed OAuth token JSON (`token_encrypted`), `scope_json`, and sealed incremental cursor (`sync_state_encrypted`).
- `hpbrain_notion_connections`: per-`tenant_id` connection row holding the sealed internal integration token (`token_encrypted`), up to 20 selected pages/databases (`scope_json`), and sealed `last_edited_time` cursor (`sync_state_encrypted`).

## Security & Isolation

- Tenant ID always comes from the verified JWT (`$this->tenantId($request)`), or from the encrypted expiring OAuth `state` parameter on `GET atlassian/callback`.
- Fixed API hosts only: `https://api.notion.com`, `https://auth.atlassian.com`, and `https://api.atlassian.com`. No user-supplied URLs, no redirect following, and no external `_links.next` URL fetching.
- Cloud IDs, Notion UUIDs, Confluence space IDs, and Jira project keys are strictly validated before interpolation into API paths or JQL.
- Secrets and tokens are encrypted at rest with `app('encrypter')->encryptString(...)` and never logged or returned by any API endpoint.
- All authenticated routes require `permission:settings.manage`. `GET atlassian/callback` is public with `throttle:30,1`.

## Incremental Sync & Rate Limits

- **Notion**: Indexes page title, properties summary, and block text (`paragraph`, `heading_1/2/3`, `bulleted_list_item`, `numbered_list_item`, `to_do`, capped at 4,000 characters), plus child pages of selected databases. Tracks `last_edited_time` per scope.
- **Confluence Cloud**: Reads pages via REST v2 (`body.storage`) converted via `TextExcerpt::fromHtml` + `clip` (4,000 characters). Tracks page version number and modified timestamp per space.
- **Jira Cloud**: Queries issues via JQL (`project IN (...) AND updated >= "..."`), indexing key, summary, status, assignee display name, priority, labels, ADF description excerpt, and recent comments excerpt.
- **429 / 503 Handling**: Both `NotionClient` and `AtlassianClient` honour `Retry-After` up to bounded limits using an injectable sleeper closure.
