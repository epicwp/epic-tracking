# Sessions & UTM Attribution Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Introduce sessions as a core plugin concept (new `epictr_sessions` table, `session_id` on visits and event log) and use them to report UTM-campaign traffic site-wide and per page.

**Architecture:** The browser decides session boundaries (cookie `epictr_session`, 30-min inactivity or new UTM values) so it works under full-page caching. Every visit beacon carries the session ID and the session's UTM values; the server upserts the session row (attributes written on insert only) and stores `session_id` on each visit/event row. Reports join `epictr_sessions` to `epictr_visits` on `session_id`.

**Tech Stack:** PHP 7.4+ (namespace `EpicTracking`, PSR-4 in `src/`), vanilla JS IIFE without build step, MySQL via `$wpdb` + `dbDelta()`. Tests: Node's built-in test runner for pure JS (no new deps), `wp eval-file` check scripts for PHP/DB, curl for AJAX endpoints.

**Spec:** `docs/superpowers/specs/2026-12-07-sessions-and-utm-design.md`

## Global Constraints

- New table name `{$wpdb->prefix}epictr_sessions`; new column `session_id varchar(36) NOT NULL DEFAULT ''` (indexed) on `epictr_visits` and `epictr_event_log`.
- `Database::DB_VERSION` → `'1.4.0'`. If the fingerprint branch (`feature/event-fingerprint-relinking`, also `1.4.0`) is merged first, use `'1.5.0'` instead.
- Migration stays on the every-request path (`Database::init()` → `maybeUpgrade()` on `plugins_loaded`). Do not gate it on activation/admin.
- Session timeout: **30 minutes** of inactivity (`30 * 60 * 1000` ms). New session also when the URL carries `utm_*` values different from the current session's. A new external referrer does **not** start a session. No midnight split.
- Cookie `epictr_session`: path `/`, `SameSite=Lax`, no `expires`.
- UTM fields: `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`; stored trimmed, `sanitize_text_field`, truncated to 255 chars.
- Session ID: lowercase UUID v4 string (36 chars); anything not matching `/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/` is treated as `''`.
- Hits without a valid session ID are still recorded exactly as today, with `session_id = ''`.
- Report date range: session is in range when `started_at` is in `[from, to)`; pageviews counted from `epictr_visits` rows joined on `session_id` (all of the session's rows, also after range end). Sessions with all five UTMs empty are excluded from campaign reports.
- Existing reports and queries must not change results.
- All admin output escaped (`esc_html`, `esc_url`, `esc_attr`); all SQL via `$wpdb->prepare`; keep the existing `phpcs:ignore` comment style.

## Testing setup

The plugin has no test framework; this plan adds only lightweight scripts under `dev/tests/` (not shipped logic):

- JS: `node --test dev/tests/` (Node ≥ 18).
- PHP/DB: the local ddev site at `~/dev/epicwpsolutions` loads the plugin from `wp-content/plugins/epic-tracking`, which is a git worktree currently on `feature/event-fingerprint-relinking`. Before Task 1, make the ddev site run this branch's code (e.g. `git -C ~/dev/epicwpsolutions/wp-content/plugins/epic-tracking switch <this-branch>` after confirming that worktree is clean, or ask the owner). PHP checks run as `cd ~/dev/epicwpsolutions && ddev wp eval-file wp-content/plugins/epic-tracking/dev/tests/<script>.php`.
- AJAX: `curl` against `https://epicwpsolutions.ddev.site/wp-admin/admin-ajax.php`.
- Check scripts use fixture rows with `visitor_id` prefixed `epictr-test-` and dates in `2001-01-xx`, and delete them at the end, so they never touch real data.

## Review Focus

1. A page served from cache with the **old `tracker.js`** posts no `session_id` → visit is still stored, `session_id = ''`, no session row. (Task 3 check.)
2. A forged/garbage `session_id` (`'; DROP`, 200 chars, uppercase non-UUID) → treated as empty, never stored. (Task 2 check.)
3. Two tabs racing: the same `session_id` arrives twice as "first" hit → exactly one session row, `pageviews = 2`, landing page/UTMs of the first insert kept. (Task 2 check.)
4. UTM values with URL-encoding, spaces, mixed case or HTML (`utm_content=Video%20X`, `<b>x</b>`, 400 chars) → decoded by the browser, stored sanitized and ≤ 255 chars, grouped case-insensitively, rendered escaped. (Tasks 4, 2, 5.)
5. A reload of the same UTM landing URL, or later pages without UTMs, must **not** start a new session; a different UTM link within 30 min must. (Task 4 tests.)

---

### Task 1: Schema: sessions table and session_id columns

**Files:**
- Modify: `src/Database.php` (`DB_VERSION`, `createTables()`)
- Modify: `uninstall.php` (drop new table)
- Modify: `dev/cleanup-data.php` (include new table)
- Create: `dev/tests/assert.php`, `dev/tests/schema-check.php`

**Interfaces:**
- Produces: table `{prefix}epictr_sessions` with columns exactly as in the spec's table (`id`, `session_id` UNIQUE, `visitor_id`, `landing_page`, `referrer`, `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`, `device_type`, `browser`, `os`, `country`, `country_code`, `pageviews` int unsigned default 1, `started_at`, `last_activity_at`); keys: `UNIQUE KEY session_id`, `KEY visitor_id`, `KEY started_at`, `KEY utm_source (utm_source(191))`, `KEY utm_campaign (utm_campaign(191))`. `session_id` column + `KEY session_id` on `epictr_visits` and `epictr_event_log`.
- Produces: `dev/tests/assert.php` defining `epictr_assert(bool $cond, string $msg): void` (logs `PASS: msg` via `WP_CLI::log`, or `WP_CLI::error("FAIL: msg")`).

- [ ] **Step 1: Write `dev/tests/schema-check.php`**

Requires `assert.php`; calls `Database::maybeUpgrade()`; asserts:
- `get_option('epictr_db_version') === Database::DB_VERSION`
- `SHOW TABLES LIKE '{prefix}epictr_sessions'` returns the table
- `SHOW COLUMNS FROM {prefix}epictr_visits LIKE 'session_id'` and same for `epictr_event_log` return a row
- `SHOW INDEX FROM {prefix}epictr_sessions WHERE Key_name='session_id'` has `Non_unique = 0`

- [ ] **Step 2: Run it, expect FAIL**

Run: `cd ~/dev/epicwpsolutions && ddev wp eval-file wp-content/plugins/epic-tracking/dev/tests/schema-check.php`
Expected: `FAIL:` on the sessions table assertion.

- [ ] **Step 3: Implement**

Bump `DB_VERSION` to `'1.4.0'` (see Global Constraints). Add the `CREATE TABLE … epictr_sessions` block and the `session_id` column + key to the two existing `CREATE TABLE` statements in `createTables()` (dbDelta formatting: two spaces after `PRIMARY KEY`, one column per line). Add `DROP TABLE IF EXISTS {$wpdb->prefix}epictr_sessions` to `uninstall.php` and the table to the list in `dev/cleanup-data.php`.

- [ ] **Step 4: Run check, expect all PASS**

Same command. Also confirm existing data survived: `ddev wp db query "SELECT COUNT(*) FROM wp_epictr_visits"` returns the same count as before Step 3.

- [ ] **Step 5: Commit**

```bash
git add src/Database.php uninstall.php dev/cleanup-data.php dev/tests/assert.php dev/tests/schema-check.php
git commit -m "feat(sessions): add sessions table and session_id columns"
```

---

### Task 2: Database write layer and input sanitizing

**Files:**
- Modify: `src/Database.php` (`logVisit`, `logEvent`, new methods)
- Create: `src/Session.php`
- Create: `dev/tests/session-write-check.php`

**Interfaces:**
- Produces in `src/Session.php` (`final class Session`, static):
  - `Session::sanitizeId(string $raw): string`: lowercased; returns it if it matches the UUID regex in Global Constraints, else `''`.
  - `Session::sanitizeUtm(string $raw): string`: `sanitize_text_field`, trim, `mb_substr(…, 0, 255)`.
  - `const UTM_KEYS = ['utm_source','utm_medium','utm_campaign','utm_term','utm_content'];`
- Produces in `Database`:
  - `upsertSession(string $sessionId, string $visitorId, string $landingPage, string $referrer, array $utm, string $deviceType, string $browser, string $os, string $country, string $countryCode): void`. `$utm` keyed by `Session::UTM_KEYS`. Single `INSERT … ON DUPLICATE KEY UPDATE pageviews = pageviews + 1, last_activity_at = %s` (current UTC `gmdate('Y-m-d H:i:s')`); `started_at`/`last_activity_at` inserted with the same UTC value (be explicit, don't rely on column default, to match how `created_at` is compared in reports). No-op when `$sessionId === ''`.
  - `touchSession(string $sessionId): void`: `UPDATE … SET last_activity_at = <utc now> WHERE session_id = %s`; no-op on `''`.
  - `logVisit(…existing params…, string $sessionId = '')`: new last param, written to `session_id`.
  - `logEvent(int $eventId, string $visitorId, string $pageUrl, string $sessionId = '')`.

- [ ] **Step 1: Write `dev/tests/session-write-check.php`** with these assertions (fixture IDs below are valid v4 UUIDs; clean up rows with `visitor_id LIKE 'epictr-test-%'` at start and end):

```php
epictr_assert(Session::sanitizeId('3F2504E0-4F89-41D3-9A0C-0305E82C3301') === '3f2504e0-4f89-41d3-9a0c-0305e82c3301', 'uppercase uuid normalised');
epictr_assert(Session::sanitizeId("'; DROP TABLE x;--") === '', 'garbage id rejected');
epictr_assert(Session::sanitizeId(str_repeat('a', 200)) === '', 'long id rejected');
epictr_assert(Session::sanitizeId('') === '', 'empty id stays empty');
epictr_assert(Session::sanitizeUtm('  <b>Video X</b> ') === 'Video X', 'utm sanitized + trimmed');
epictr_assert(mb_strlen(Session::sanitizeUtm(str_repeat('x', 400))) === 255, 'utm truncated to 255');

$sid = '11111111-1111-4111-8111-111111111111';
$utmA = ['utm_source'=>'youtube','utm_medium'=>'video','utm_campaign'=>'c1','utm_term'=>'','utm_content'=>'video-x'];
$utmB = ['utm_source'=>'google','utm_medium'=>'cpc','utm_campaign'=>'c2','utm_term'=>'','utm_content'=>''];
Database::upsertSession($sid, 'epictr-test-1', '/landing/', 'https://youtube.com/', $utmA, 'desktop', 'Chrome', 'macOS', 'Netherlands', 'NL');
Database::upsertSession($sid, 'epictr-test-1', '/second/', '', $utmB, 'desktop', 'Chrome', 'macOS', 'Netherlands', 'NL');
// one row, pageviews 2, first insert's attributes kept
epictr_assert($count === 1, 'race: exactly one session row');
epictr_assert((int)$row['pageviews'] === 2, 'pageviews incremented');
epictr_assert($row['landing_page'] === '/landing/' && $row['utm_source'] === 'youtube', 'first-insert attributes kept');

Database::upsertSession('', 'epictr-test-2', '/x/', '', $utmA, '', '', '', '', '');
epictr_assert(<no row for epictr-test-2>, 'empty session id writes nothing');

Database::logVisit('epictr-test-1', '/landing/', '', 'UA', 'desktop', 'Chrome', 'macOS', 'Netherlands', 'NL', $sid);
epictr_assert(<visit row for epictr-test-1 has session_id $sid>, 'visit linked to session');
Database::logEvent(1, 'epictr-test-1', '/landing/', $sid);
epictr_assert(<event_log row for epictr-test-1 has session_id $sid>, 'event linked to session');
```

- [ ] **Step 2: Run, expect FAIL** (`Class "EpicTracking\Session" not found`)

Run: `cd ~/dev/epicwpsolutions && ddev wp eval-file wp-content/plugins/epic-tracking/dev/tests/session-write-check.php`

- [ ] **Step 3: Implement `Session` and the `Database` methods** per Interfaces. Composer autoload is PSR-4 on `src/` (no classmap entries), so `src/Session.php` loads without further changes.

- [ ] **Step 4: Run, expect all PASS**

- [ ] **Step 5: Commit**

```bash
git add src/Session.php src/Database.php dev/tests/session-write-check.php
git commit -m "feat(sessions): add session upsert and link visits/events to sessions"
```

---

### Task 3: Tracking endpoints accept session data

**Files:**
- Modify: `src/Tracker.php` (`handleTrackVisit`, `handleTrackEvent`)
- Create: `dev/tests/endpoint-check.sh`

**Interfaces:**
- Consumes: `Session::sanitizeId`, `Session::sanitizeUtm`, `Session::UTM_KEYS`, `Database::upsertSession`, `Database::touchSession`, extended `logVisit`/`logEvent` (Task 2).
- Produces (POST contract used by Task 4): `epictr_track_visit` accepts optional `session_id` and `utm_source`…`utm_content`; `epictr_track_event` accepts optional `session_id`.

- [ ] **Step 1: Write `dev/tests/endpoint-check.sh`**

Bash script (`set -euo pipefail`) that, against `https://epicwpsolutions.ddev.site/wp-admin/admin-ajax.php` with a browser UA (`-A 'Mozilla/5.0 (Macintosh) Chrome/120'`, `-k`):
1. POSTs `action=epictr_track_visit&visitor_id=epictr-test-ep1&page_url=/ep-landing/&referrer=https://youtube.com/&session_id=22222222-2222-4222-8222-222222222222&utm_source=youtube&utm_content=Video%20X`, then `page_url=/ep-second/` with the same session and no utm.
2. POSTs a visit **without** `session_id` for `visitor_id=epictr-test-ep2` (old cached tracker).
3. POSTs a visit with session `33333333-3333-4333-8333-333333333333` and a bot UA (`Googlebot`), `visitor_id=epictr-test-ep3`.
4. Asserts via `ddev wp db query --skip-column-names`:
   - session `2222…` exists, `pageviews=2`, `landing_page='/ep-landing/'`, `utm_content='Video X'`
   - 2 visit rows for `epictr-test-ep1` with that `session_id`
   - 1 visit row for `epictr-test-ep2` with `session_id=''`, and no session row for `epictr-test-ep2`
   - no session row and no visit for `epictr-test-ep3`
5. Deletes all `epictr-test-ep%` rows from the three tables; prints `ALL PASS`.

- [ ] **Step 2: Run, expect FAIL** on the session-exists assertion.

Run: `bash dev/tests/endpoint-check.sh`

- [ ] **Step 3: Implement**

In `handleTrackVisit`, after bot filter and UA/geo parsing: read `session_id` via `Session::sanitizeId`, build `$utm` from POST via `Session::sanitizeUtm` for each key; call `Database::upsertSession(...)` with `$pageUrl` as landing page, then `logVisit(..., $sessionId)`. In `handleTrackEvent`: read `session_id`, pass to `logEvent`, then `Database::touchSession($sessionId)`. Keep the existing `phpcs:ignore` nonce comment.

- [ ] **Step 4: Run, expect `ALL PASS`**

- [ ] **Step 5: Commit**

```bash
git add src/Tracker.php dev/tests/endpoint-check.sh
git commit -m "feat(sessions): accept session id and UTM params in tracking endpoints"
```

---

### Task 4: Client-side session logic in tracker.js

**Files:**
- Modify: `assets/js/tracker.js`
- Create: `dev/tests/tracker-session.test.js`

**Interfaces:**
- Consumes: POST contract from Task 3.
- Produces (pure functions, defined at the top of the IIFE before the `epictrConfig` guard, and exported via `if (typeof module !== 'undefined' && module.exports) module.exports = {...}` so Node can `require` the file):
  - `parseUtm(search: string): {utm_source, utm_medium, utm_campaign, utm_term, utm_content}`: via `URLSearchParams`; missing → `''`; values trimmed.
  - `hasUtm(utm): boolean`: any value non-empty.
  - `decideSession(state: {id, t, u} | null, utm, nowMs: number, newId: () => string): {id, t, u, isNew}`: `u` is the session's UTM object. New session when `state` is null, `nowMs - state.t > 1800000`, or `hasUtm(utm)` and any UTM value differs from `state.u`. New session gets `u = utm`; continued session keeps `state.u`. Always `t = nowMs`.
  - `serializeState(state): string` / `parseState(cookieValue: string): state | null`: `encodeURIComponent(JSON.stringify({id, t, u}))`; `parseState` returns `null` on any parse error, missing `id`, or non-numeric `t`.

Note: under `node`, `window`/`document` don't exist; the guard `if (typeof epictrConfig === 'undefined') return;` must run *after* the export, and nothing above it may touch `document`.

- [ ] **Step 1: Write `dev/tests/tracker-session.test.js`** using `node:test` + `node:assert/strict`, `require('../../assets/js/tracker.js')`, fixed `now = 1_700_000_000_000`, `newId = () => 'new-id'`:

```js
test('no state -> new session', () => { const s = decideSession(null, EMPTY, now, newId); assert.equal(s.isNew, true); assert.equal(s.id, 'new-id'); });
test('29 min idle -> same session', () => { const s = decideSession({id:'a', t: now - 29*60e3, u: EMPTY}, EMPTY, now, newId); assert.equal(s.isNew, false); assert.equal(s.id, 'a'); assert.equal(s.t, now); });
test('exactly 30 min -> same session', () => { assert.equal(decideSession({id:'a', t: now - 30*60e3, u: EMPTY}, EMPTY, now, newId).isNew, false); });
test('31 min idle -> new session', () => { assert.equal(decideSession({id:'a', t: now - 31*60e3, u: EMPTY}, EMPTY, now, newId).isNew, true); });
test('reload same UTM link -> same session', () => { assert.equal(decideSession({id:'a', t: now - 60e3, u: YT_X}, YT_X, now, newId).isNew, false); });
test('later page without UTM keeps session UTMs', () => { const s = decideSession({id:'a', t: now - 60e3, u: YT_X}, EMPTY, now, newId); assert.equal(s.isNew, false); assert.deepEqual(s.u, YT_X); });
test('different UTM within 30 min -> new session', () => { const s = decideSession({id:'a', t: now - 60e3, u: YT_X}, YT_Y, now, newId); assert.equal(s.isNew, true); assert.deepEqual(s.u, YT_Y); });
test('UTM arriving on non-UTM session -> new session', () => { assert.equal(decideSession({id:'a', t: now - 60e3, u: EMPTY}, YT_X, now, newId).isNew, true); });
test('parseUtm decodes and trims', () => { assert.equal(parseUtm('?utm_source=youtube&utm_content=Video%20X+').utm_content, 'Video X'); assert.equal(parseUtm('?foo=1').utm_source, ''); });
test('state round-trips', () => { const st = {id:'a', t: now, u: YT_X}; assert.deepEqual(parseState(serializeState(st)), st); });
test('corrupt cookie -> null', () => { assert.equal(parseState('%7Bnot-json'), null); assert.equal(parseState(encodeURIComponent('{"t":1}')), null); });
```
(`EMPTY`, `YT_X` = `{utm_source:'youtube', utm_medium:'video', utm_campaign:'c', utm_term:'', utm_content:'video-x'}`, `YT_Y` same with `video-y`.)

- [ ] **Step 2: Run, expect FAIL**

Run: `node --test dev/tests/`
Expected: failures (`decideSession is not a function`).

- [ ] **Step 3: Implement**

Add the pure functions. In the runtime part: read cookie `epictr_session` → `parseState` → `decideSession(state, parseUtm(location.search), Date.now(), generateUUID)` → write cookie (`path=/; SameSite=Lax`, no expires). Visit beacon adds `session_id` and the five `utm_*` from `session.u` (sent on every pageview so a lost first beacon still attributes the session; server ignores them on duplicate). Click handler: add `session_id` to the event beacon and rewrite the cookie with `t = Date.now()`.

- [ ] **Step 4: Run, expect all tests pass**

Run: `node --test dev/tests/`

- [ ] **Step 5: Browser check**

In the ddev site (logged out / incognito, since administrators are excluded by default), open `https://epicwpsolutions.ddev.site/?utm_source=youtube&utm_content=video-x`, then click to two other pages. Verify: `ddev wp db query "SELECT session_id,landing_page,utm_source,utm_content,pageviews FROM wp_epictr_sessions ORDER BY id DESC LIMIT 1"` shows `pageviews=3`, landing `/`, the UTMs; the three newest `wp_epictr_visits` rows share that `session_id`. Then open `/?utm_source=youtube&utm_content=video-y` → a new session row.

- [ ] **Step 6: Commit**

```bash
git add assets/js/tracker.js dev/tests/tracker-session.test.js
git commit -m "feat(sessions): determine sessions client-side and send UTM data"
```

---

### Task 5: Campaign report queries

**Files:**
- Modify: `src/Database.php` (new read methods)
- Create: `dev/tests/campaign-query-check.php`

**Interfaces:**
- Consumes: schema from Task 1.
- Produces (all `$dateFrom`/`$dateTo` are SQL datetimes `[from, to)` on `s.started_at`; `$utm` is an array keyed by `Session::UTM_KEYS` matching exact values, `''` matching `''`):
  - `getCampaignStats(string $dateFrom, string $dateTo, int $perPage = 25, int $page = 1, string $orderBy = 'sessions', string $order = 'DESC'): array`: rows `{utm_source, utm_medium, utm_campaign, utm_term, utm_content, sessions, visitors, pageviews}`, grouped by the five UTMs, excluding all-empty. `$orderBy` whitelist: `sessions`, `visitors`, `pageviews`, `utm_source`, `utm_campaign`.
  - `getCampaignStatsCount(string $dateFrom, string $dateTo): int`: number of groups.
  - `getCampaignLandingPages(array $utm, string $dateFrom, string $dateTo): array`: rows `{page_url, sessions}` ordered by `sessions` DESC (from `s.landing_page`).
  - `getCampaignPages(array $utm, string $dateFrom, string $dateTo): array`: rows `{page_url, sessions, pageviews}` over all visits of the matching sessions, ordered by `sessions` DESC.
  - `getFirstSessionDate(): ?string`: `MIN(started_at)` from `epictr_sessions` as `'Y-m-d'`, or `null` when the table is empty.
  - `getPageCampaigns(string $pageUrl, string $dateFrom, string $dateTo, int $limit = 10): array`: rows `{utm_source, utm_medium, utm_campaign, utm_term, utm_content, landed, later}` for UTM sessions that have a visit on `$pageUrl`; `landed` = sessions whose `landing_page = $pageUrl`, `later` = the others; ordered by `landed + later` DESC.

- [ ] **Step 1: Write `dev/tests/campaign-query-check.php`**

Fixture (all `visitor_id` `epictr-test-q*`, `started_at`/`created_at` in 2001-01; range `['2001-01-01 00:00:00','2001-01-02 00:00:00')`):
- S1: visitor q1, youtube/video/c/''/video-x, landing `/a/`, started `2001-01-01 10:00`, visits `/a/`, `/pricing/`
- S2: visitor q1, **YouTube**/video/c/''/video-x, landing `/a/`, started `2001-01-01 12:00`, visits `/a/`
- S3: visitor q2, youtube/video/c/''/video-x, landing `/b/`, started `2001-01-01 23:50`, visits `/b/` at 23:50, `/pricing/` at `2001-01-02 00:10`
- S4: visitor q3, youtube/video/c/''/video-y, landing `/pricing/`, started `2001-01-01 09:00`, visits `/pricing/`
- S5: visitor q4, no UTMs, landing `/a/`, started `2001-01-01 09:00`, visits `/a/`
- S6: visitor q5, video-x, started `2001-01-02 01:00` (outside range), visits `/a/`

Assert:
- `getCampaignStats` returns 2 rows; video-x row: `sessions=3`, `visitors=2`, `pageviews=5` (S1:2, S2:1, S3:2, incl. the post-midnight one); video-y: `sessions=1`, `pageviews=1`. (S2's `YouTube` groups with `youtube`; S5 and S6 absent.)
- `getCampaignStatsCount === 2`
- `getCampaignLandingPages(video-x)` → `/a/`:2, `/b/`:1
- `getCampaignPages(video-x)` → `/a/` sessions 2 pageviews 2; `/pricing/` sessions 2 pageviews 2; `/b/` sessions 1
- `getPageCampaigns('/pricing/')` → video-x: `landed=0, later=2`; video-y: `landed=1, later=0`
- `getCampaignStats` with `$orderBy = 'sessions; DROP'` falls back to `sessions` without error
- `getFirstSessionDate()` returns a `'Y-m-d'` string ≤ `'2001-01-01'` while the fixture exists

- [ ] **Step 2: Run, expect FAIL** (undefined method).

Run: `cd ~/dev/epicwpsolutions && ddev wp eval-file wp-content/plugins/epic-tracking/dev/tests/campaign-query-check.php`

- [ ] **Step 3: Implement the five methods** per Interfaces. Join `epictr_visits v ON v.session_id = s.session_id`; use `COUNT(DISTINCT s.session_id)` and `COUNT(v.id)`.

- [ ] **Step 4: Run, expect all PASS.** Also run `schema-check.php` and `session-write-check.php` again.

- [ ] **Step 5: Commit**

```bash
git add src/Database.php dev/tests/campaign-query-check.php
git commit -m "feat(campaigns): add campaign report queries"
```

---

### Task 6: Campaigns admin screen with drill-down

**Files:**
- Modify: `src/Admin.php` (submenu, `renderCampaigns()`)
- Create: `templates/admin-campaigns.php`
- Modify: `assets/css/admin.css` (only if existing classes don't cover it)

**Interfaces:**
- Consumes: `getCampaignStats`, `getCampaignStatsCount`, `getCampaignLandingPages`, `getCampaignPages`, `getFirstSessionDate` (Task 5).
- Produces: admin page slug `epic-tracking-campaigns`, visible submenu "Campaigns" (between the dashboard and Settings). Query args: `date_from`, `date_to`, `paged`, `csort`, `corder`; drill-down when `drill=1` with `f_source`, `f_medium`, `f_campaign`, `f_term`, `f_content` (prefixed so they don't collide with real `utm_*` params).

- [ ] **Step 1: Implement `Admin::renderCampaigns(): void`**: same date-range parsing as `renderAllVisits()` (extract a private `parseDateRange(): array{dateFrom, dateTo, sqlFrom, sqlTo}` helper and use it in the new method only; don't refactor existing methods in this task). Uses `PER_PAGE_FULL`. In drill-down mode it loads landing pages and all pages for the `f_*` combination instead of the stats table.

- [ ] **Step 2: Build `templates/admin-campaigns.php`** reusing the markup/classes of `templates/admin-all-visits.php` (date picker, `epictr-table`, sortable headers, pagination, `epictr-empty-state`). Columns: Source, Medium, Campaign, Content, Term, Sessions, Visitors, Pageviews; empty values shown as `—`. Each row links to its drill-down. Drill-down shows the combination as a heading, a back link, and two tables: "Landing pages" (Page, Sessions) and "Pages visited" (Page, Sessions, Pageviews); page cells link to the existing page-detail screen (`page=epic-tracking-page-detail&page_url=…` with the same date range). Every echoed value escaped.

   **Pre-session data notice:** when `getFirstSessionDate()` is `null`, or `$dateFrom` is earlier than it, show an info notice above the table: "Campaign data is available from %s." (date formatted with `date_i18n(get_option('date_format'), …)`), or "No campaign data has been collected yet." when `null`. Translatable via `epic-tracking` text domain.

- [ ] **Step 3: Verify in the browser**

Seed or reuse data from Task 4's browser check. Open Tracking → Campaigns: the video-x/video-y rows appear with correct counts; sorting by each sortable column works; clicking a row shows its landing pages and pages visited; links to page detail work. Pick a date range starting before the first session: the availability notice shows. Inject a visit with `utm_content=<script>alert(1)</script>` via curl: it renders as text, no alert (don't click anything that could open a dialog; inspect the DOM).

- [ ] **Step 4: Commit**

```bash
git add src/Admin.php templates/admin-campaigns.php assets/css/admin.css
git commit -m "feat(campaigns): add Campaigns admin screen with drill-down"
```

---

### Task 7: Campaigns block on page detail

**Files:**
- Modify: `src/Admin.php` (`renderPageDetail()`)
- Modify: `templates/admin-page-detail.php` (new section after "Top Referrers", ~line 143)

**Interfaces:**
- Consumes: `getPageCampaigns` (Task 5); drill-down URL format from Task 6.

- [ ] **Step 1: Implement**: `$campaigns = Database::getPageCampaigns($pageUrl, $sqlFrom, $sqlTo);` in `renderPageDetail()`; a section titled "Campaigns" (dashicon `megaphone`) matching the Top Referrers markup, columns Source, Medium, Campaign, Content, Landed here, Reached later; each row links to the Campaigns drill-down; empty state "No campaign traffic for this period."

- [ ] **Step 2: Verify in the browser**: page detail for `/pricing/` and for the UTM landing page from Task 4 show the expected landed/later split; a page without campaign traffic shows the empty state; Top Referrers and the other blocks are unchanged.

- [ ] **Step 3: Commit**

```bash
git add src/Admin.php templates/admin-page-detail.php
git commit -m "feat(campaigns): show campaign traffic on page detail"
```

---

### Task 8: Seed data with sessions

**Files:**
- Modify: `dev/seed-data.php`

- [ ] **Step 1: Implement**: group the seeded visits into sessions (same visitor, gaps < 30 min share a `session_id` generated with `wp_generate_uuid4()`), insert matching `epictr_sessions` rows (landing page = first visit, `pageviews` = visit count) and set `session_id` on seeded visits and event-log rows. About 30% of sessions get UTMs from a weighted list including `youtube/video/<campaign>/<video-a|video-b|video-c>`, `newsletter/email/<month>`, `facebook/social/…`.

- [ ] **Step 2: Verify**: `ddev wp eval-file wp-content/plugins/epic-tracking/dev/cleanup-data.php` then `… dev/seed-data.php` on a throwaway DB snapshot (`ddev snapshot` first, `ddev snapshot restore` after). The Campaigns screen and page detail show plausible data; the existing dashboard numbers look like before.

- [ ] **Step 3: Commit**

```bash
git add dev/seed-data.php
git commit -m "chore(dev): seed sessions and UTM data"
```

---

### Task 9: Release hygiene: version constant and privacy text

**Files:**
- Modify: `.releaserc` (`prepareCmd`)
- Modify: `epic-tracking.php:21`
- Modify: `readme.txt` (lines ~38, 75-77, 85, 101)

- [ ] **Step 1: Fix the release step**: in `.releaserc` replace both `EPT_VERSION` occurrences in the `sed` with `EPICTR_VERSION`. Set `define('EPICTR_VERSION', '1.3.8');` (current released version; semantic-release bumps it on the next release).

- [ ] **Step 2: Verify the sed**: run the sed expression locally on a temp copy with version `9.9.9`:
`f=$(mktemp) && cp epic-tracking.php "$f" && sed -i '' "s/define('EPICTR_VERSION', '.*')/define('EPICTR_VERSION', '9.9.9')/" "$f" && grep EPICTR_VERSION "$f"` → shows `9.9.9`. (CI runs GNU `sed -i` without `''`; only the expression is being checked here.)

- [ ] **Step 3: Update `readme.txt`**: description line 38, the cookie FAQ, the privacy section and line 101 describe two first-party cookies: `epictr_visitor_id` (random anonymous ID, 365 days) and `epictr_session` (expires when the browser closes; random session ID, last-activity time and campaign (UTM) tags of the visit; no personal data). Add a short feature bullet for "Campaign tracking (UTM parameters) and sessions" to the feature list.

- [ ] **Step 4: Commit**

```bash
git add .releaserc epic-tracking.php readme.txt
git commit -m "fix: keep EPICTR_VERSION in sync on release; document session cookie"
```

---

## Final verification

- [ ] `node --test dev/tests/` passes.
- [ ] All `dev/tests/*-check.php` scripts and `dev/tests/endpoint-check.sh` print only PASS.
- [ ] On the ddev site: dashboard, all-visits, all-events and page-detail numbers for an existing date range are identical before and after the branch (compare with a DB snapshot taken before Task 1).
