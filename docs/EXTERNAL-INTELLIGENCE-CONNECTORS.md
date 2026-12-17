# Group 8: External Intelligence Connectors

Read-only, SSRF-safe external intelligence connectors that ingest public news, search results, macroeconomic indicators, and Indian regulatory/open-data updates into `hpbrain_operational_records` via `IngestionService`.

## Architecture & Security Guarantees

- **No arbitrary user-supplied hosts**: Every connector communicates exclusively over HTTPS with a fixed upstream host (or config allow-listed feed URLs locked to `rbi.org.in` / `sebi.gov.in`). Non-443 ports, URL userinfo, redirects (`allow_redirects => false`), and non-HTTPS canonical links are rejected.
- **No HTML scraping**:
  - `gsearch` uses Google Programmable Search JSON API (`https://www.googleapis.com/customsearch/v1`).
  - `gnews` uses Google News public RSS (`https://news.google.com/rss/search`).
  - `worldbank` uses World Bank Open Data JSON API v2 (`https://api.worldbank.org/v2`).
  - `datagovin` uses `https://api.data.gov.in/resource/<id>`.
  - `mca` **does NOT scrape `mca.gov.in`**. MCA has no official public API; this connector is implemented strictly as **MCA Company Master Data (via data.gov.in)** (`https://api.data.gov.in/resource/<id>`) and is labeled accordingly across the API, UI, and documentation.
  - `rbi` uses allow-listed official RSS feeds on `rbi.org.in`.
  - `sebi` uses allow-listed official RSS feeds on `sebi.gov.in`.
- **Safe XML parsing**: All RSS/Atom feeds are parsed with `LIBXML_NONET | LIBXML_NOCDATA`, and any XML payload containing `<!DOCTYPE` or `<!ENTITY` is rejected before parsing.
- **Encrypted credentials & tenant isolation**: API keys (`gsearch`, `datagovin`, `mca`) are write-only, sealed per tenant with `app('encrypter')->encryptString(...)`, never logged, and never returned in API responses.
- **Operational safeguards**:
  - Identifying `User-Agent: EnterpriseBrain/1.0` (no contact emails or secrets).
  - 5 MB response cap, `ETag` / `If-Modified-Since` conditional GET caching (`304 Not Modified`), and `429`/`503` `Retry-After` backoff.
  - Per-tenant daily query cap for Google Search (`config('brain.external_intel.gsearch_daily_cap', 100)`).
  - Per-tenant watch-topic limit of 20, per-run item cap of 200, manual `Sync now` trigger (no background cron).
  - URL-hash deduplication (`ext:<sha256(canonical_url)>`) with `sync_mode = 'upsert'` and `measure_optional = true`.

## Per-Source Verification Status

| Service | `sourceType` | Fixed Upstream Host | Auth | Verified by me (unit/feature test) | Must verify live |
|---|---|---|---|---|---|
| `gsearch` | `external_search` | `www.googleapis.com` | API key (sealed) + `cx` | Request shape, `User-Agent`, daily quota cap enforcement, HTML/script stripping, `https://` URL validation, `ext:<sha256>` dedup (`Http::fake`) | Real Google Programmable Search API key + `cx` quota & `pagemap` fields |
| `gnews` | `external_news` | `news.google.com` | None | RSS query parameters, `LIBXML_NONET` + DOCTYPE/XXE rejection, HTML excerpt stripping, `ETag`/`304` handling (`Http::fake`) | Live Google News RSS availability & regional `hl`/`gl` feed results |
| `worldbank` | `worldbank` | `api.worldbank.org` | None | Curated indicator search, `[meta, records]` JSON parsing, numeric `metric_value` persistence, paging (`Http::fake`) | Live World Bank v2 indicator coverage for chosen country/year combinations |
| `datagovin` | `datagovin` | `api.data.gov.in` | API key (sealed) + `resource_id` | Resource ID path-traversal rejection, `filters[...]` validation, `limit`/`offset` paging (`Http::fake`) | Live `data.gov.in` API key & exact field names for target dataset resource ID |
| `mca` | `mca` | `api.data.gov.in` | API key (sealed) + `resource_id` | **MCA Company Master Data (via data.gov.in)** mapping (`CompanyName`, `CIN`, `CompanyStatus`, `CompanyROCcode`), watch-topic filter (`Http::fake`) | Exact `data.gov.in` MCA Company Master Data resource ID and column casing in your chosen state dataset |
| `rbi` | `rbi` | `rbi.org.in` | None | Config allow-list host enforcement (`rbi.org.in`), topic filtering, `429 Retry-After` backoff, `ETag`/`304` cache hit (`Http::fake`) | Live RBI RSS feed XML URLs (`pressreleases_rss.xml`, `notifications_rss.xml`, etc.) |
| `sebi` | `sebi` | `sebi.gov.in` | None | Config allow-list host enforcement (`sebi.gov.in`), atomic sync lock (`409 sync_active`), connection delete (`Http::fake`) | Live SEBI RSS feed XML URLs (`sebirss.xml` query parameters) |
