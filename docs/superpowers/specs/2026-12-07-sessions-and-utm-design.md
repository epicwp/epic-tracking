# Sessions & UTM Attribution — Design

**Date:** 2026-12-07
**Status:** Approved (brainstorming): pending implementation plan
**Plugin:** epic-tracking

## Why

The site owner wants to see how much traffic a specific source (e.g. one YouTube video, tagged via UTM parameters) brings in, and to which pages that traffic goes — both site-wide and per page. Today the plugin cannot answer this: `page_url` is reduced to its path before storage (`Tracker::getCurrentPageUrl()`, `src/Tracker.php:122`), so UTM parameters are discarded, and there is no notion of a "visit" that ties multiple pageviews together.

The fix is to introduce **sessions as a core concept** of the plugin, not as a UTM-only add-on. UTM attribution is the first consumer; session-level metrics (pages per session, bounce rate, duration, clicks per campaign) become possible later on the same foundation.

## Concepts

- **Visitor** — the browser. Unchanged: `epictr_visitor_id` cookie, 365 days (`assets/js/tracker.js:6`).
- **Session** — one visit by a visitor. All pageviews and event triggers within it share a `session_id`. Session-level attributes (landing page, referrer, UTM tags, device, country) are stored once, on the session.

### Session rules

A pageview starts a **new session** when any of these hold:

1. There is no current session.
2. More than **30 minutes** have passed since the last activity (pageview or tracked event) in the current session.
3. The URL carries UTM parameters whose values differ from the current session's UTM values (a new campaign arrival). A URL without any `utm_*` param never starts a new session by itself.

Deliberately **not** a rule (owner's decision): a new external referrer does not start a new session. Otherwise a visitor returning from a payment provider (Mollie, Stripe, PayPal), OAuth/SSO or similar round-trip would land in a fresh, unattributed session and a purchase could never be credited to the campaign. Trade-off accepted: a visitor who returns via Google within 30 minutes stays attributed to the original campaign (same as GA4).

No split at midnight (GA4/Plausible behaviour, not Universal Analytics).

Otherwise the pageview joins the current session and refreshes its last-activity time.

## Goals

1. Every new pageview and event trigger is linked to a session.
2. Each session records landing page, referrer, the five UTM tags (`utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`), device/browser/OS and country — once, from its first pageview.
3. Admin can see, for a date range, traffic per UTM combination: sessions, unique visitors, pageviews, and which pages those sessions landed on and went on to.
4. Admin can see, on a page's detail screen, which campaigns brought traffic to that page, split into *landed here* vs *arrived here later in the session*.
5. Works with full-page caching (session logic runs client-side, like the visitor ID).

## Non-goals (for now)

- Session metrics in the UI (bounce rate, pages/session, duration). The data model supports them; the screens come later.
- Campaign → event-click attribution in the UI. `session_id` is stored on `epictr_event_log` so this becomes a query, not a migration, later.
- Backfilling sessions for historical visits. Old rows keep `session_id = ''` and simply don't appear in campaign reports; all existing reports keep working unchanged. Historical UTMs were never stored and cannot be recovered. Reconstructing sessions (without UTMs) from `visitor_id` + `created_at` with the 30-minute rule remains possible later, and becomes worthwhile once session metrics appear in the UI. The Campaigns screen shows a notice when the selected range starts before the first session ("Campaign data is available from <date>.").
- Other click IDs (`gclid`, `fbclid`) or custom campaign params.
- Cross-device / cross-domain sessions.

## Anti-goals

- Breaking or changing the numbers in any existing report.
- Breaking tracking on cached pages (server-side session handling via PHP sessions or server-set cookies is ruled out for this reason).
- Running the schema migration only on activation/admin (see the 1.3.8 incident — `maybeUpgrade()` must stay on the every-request path).

## Approaches considered

1. **Separate `epictr_sessions` table (chosen).** One row per session holding session-level attributes; `epictr_visits` and `epictr_event_log` get a `session_id` column. Counting per campaign is a plain `GROUP BY` on sessions; pageview journeys are a join on `session_id`. Room for future session data. Cost: one extra table and joins in reports.
2. **`session_id` + UTM columns on `epictr_visits` only.** No new table; UTMs live on the first pageview of the session. Every report must first locate "the first row of the session", which gets messy as more session-level data is added. Rejected.
3. **UTM columns copied onto every pageview (no session concept).** Simplest, but duplicates data per pageview, makes "sessions per campaign" ambiguous, and doesn't give the plugin a session model. Rejected — the owner explicitly wants sessions as a core concept.

## Data model

Bump `Database::DB_VERSION`. Note: the pending fingerprint plan (`docs/superpowers/plans/2026-05-05-event-fingerprint-relinking.md`) bumps to `1.4.0`; whichever ships second takes the next version (`1.5.0`). `dbDelta()` in `createTables()` handles the new table and new columns; `maybeUpgrade()` already runs on every request.

### New table `{prefix}epictr_sessions`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint unsigned AI PK | |
| `session_id` | varchar(36) NOT NULL | client-generated UUID, **UNIQUE** |
| `visitor_id` | varchar(64) NOT NULL | indexed |
| `landing_page` | varchar(500) NOT NULL | path, same normalisation as `page_url` |
| `referrer` | varchar(500) DEFAULT '' | full referrer as today |
| `utm_source` | varchar(255) NOT NULL DEFAULT '' | indexed |
| `utm_medium` | varchar(255) NOT NULL DEFAULT '' | |
| `utm_campaign` | varchar(255) NOT NULL DEFAULT '' | indexed |
| `utm_term` | varchar(255) NOT NULL DEFAULT '' | |
| `utm_content` | varchar(255) NOT NULL DEFAULT '' | |
| `device_type`, `browser`, `os`, `country`, `country_code` | as on `epictr_visits` | from the first pageview |
| `pageviews` | int unsigned NOT NULL DEFAULT 1 | incremented per pageview |
| `started_at` | datetime NOT NULL DEFAULT CURRENT_TIMESTAMP | indexed |
| `last_activity_at` | datetime NOT NULL DEFAULT CURRENT_TIMESTAMP | |

UTM values are stored as received (trimmed, sanitised, truncated to 255). Grouping is effectively case-insensitive because the table uses the site's default `_ci` collation, so `YouTube` and `youtube` group together.

### Changed tables

- `epictr_visits`: add `session_id varchar(36) NOT NULL DEFAULT ''`, indexed.
- `epictr_event_log`: add `session_id varchar(36) NOT NULL DEFAULT ''`, indexed.

Existing columns on `epictr_visits` (referrer, device, country …) stay as they are, so no existing query changes.

## Tracking flow

### Client (`assets/js/tracker.js`)

- Session state is kept in a second first-party cookie `epictr_session` (path `/`, `SameSite=Lax`, no `expires` → browser-session cookie) containing the session ID, last-activity timestamp and a compact form of the session's UTM values. No personal data. A cookie (not `sessionStorage`) so that sessions survive opening links in new tabs — owner approved adding this second cookie.
- On page load: parse `window.location.search` for the five `utm_*` params, evaluate the session rules above, create or reuse the session, update last-activity, write the cookie.
- The visit beacon (`epictr_track_visit`) gains `session_id` and the session's five UTM values, sent on every pageview (the server only uses them when it inserts the session row, so a lost first beacon still yields an attributed session). No separate `is_new_session` flag: the upsert makes it unnecessary.
- The event beacon (`epictr_track_event`) gains `session_id` and also refreshes last-activity.

### Server (`src/Tracker.php`, `src/Database.php`)

- `handleTrackVisit`: after the existing bot filter, upsert the session by `session_id`:
  `INSERT … ON DUPLICATE KEY UPDATE pageviews = pageviews + 1, last_activity_at = NOW()`. Landing page, referrer, UTMs, device and geo are only written on insert. Then insert the visit row with `session_id`.
  This makes the server tolerant of a lost first beacon or two tabs racing to create the same session.
- `handleTrackEvent`: store `session_id` on the event log row and bump `last_activity_at`.
- Missing/invalid `session_id` (e.g. an old cached `tracker.js`): accept the hit as today with `session_id = ''`. Validate format as a UUID; otherwise treat as empty.

### Cache busting

`EPICTR_VERSION` is still `'1.3.6'` while the plugin header says `1.3.8` (`epic-tracking.php:21`). Root cause: the `prepareCmd` in `.releaserc` rewrites `define('EPT_VERSION', …)`, a constant name that no longer exists. Since `tracker.js` is enqueued with this version, browsers/CDNs would keep serving the old tracker. Fix: point the `sed` at `EPICTR_VERSION` and set the constant to the current version.

### Readme / privacy text

`readme.txt` (lines 38, 77, 85, 101) promises a single cookie. Update the description, the cookie FAQ and the privacy section to describe both cookies: `epictr_visitor_id` (anonymous ID, 365 days) and `epictr_session` (browser-session cookie with a random session ID, last-activity time and campaign tags; no personal data).

## Admin UI

### New screen: Campaigns (submenu "Campaigns" under Tracking)

Same date-range picker as the dashboard.

**Date-range semantics (design call):** a session belongs to the range if its `started_at` falls inside it. All pageviews of those sessions count, including ones after the range end (e.g. a session starting 23:50 on the last day). Pageview and page counts are computed from `epictr_visits` rows joined on `session_id`, not from the `epictr_sessions.pageviews` counter, so they agree with actual stored visits. The same semantics apply to the page-detail Campaigns block.

Main table, one row per UTM combination (source / medium / campaign / content / term), sessions with all UTMs empty excluded:

```
Source   Medium  Campaign      Content     Sessions  Visitors  Pageviews
youtube  video   cursus-2026   video-x        120        80        210
youtube  video   cursus-2026   video-y        300       270        330
newsletter email dec-2026      —               45        44         90
```

Sortable, paginated like existing tables. Clicking a row opens a drill-down (same screen, filtered by that combination):

- **Landing pages:** page → sessions that landed there.
- **All pages visited:** page → sessions that viewed it, pageviews. This answers "video X → which pages".

### Page detail: new "Campaigns" block

Next to "Top Referrers" on `templates/admin-page-detail.php`: UTM combinations whose sessions included this page, with two counts — **Landed here** and **Reached later** (session viewed this page but landed elsewhere).

## Dev data

Extend `dev/seed-data.php` to generate sessions (some with UTMs) and link seeded visits/events to them, so the new screens can be checked locally.

## Left to the builder

- Exact cookie encoding and UUID validation regex.
- Query shapes and indexes beyond those listed, as long as reports stay fast on a few million visit rows.
- Visual styling, reusing existing admin CSS components.
- Whether the drill-down is a separate hidden page or a query-arg mode of the Campaigns page (follow the existing page-detail pattern).
