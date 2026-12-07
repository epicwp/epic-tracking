# Event Fingerprint & Re-linking Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make event-element bindings resilient to template/Elementor/text edits by capturing a content-level fingerprint per event and adding a tiered resolver in the visual editor that proposes auto-relinks for high/medium confidence cases and surfaces a manual re-link UI for the rest.

**Architecture:** Add one `fingerprint LONGTEXT` column to `epictr_events`. Capture fingerprint client-side at event-save time and on first-visit backfill for currently-healthy events. In visual mode only, run a deterministic rule-based resolver against the saved fingerprint when a selector breaks. Frontend tracker is unchanged. UI surfaces three statuses (healthy / suggested re-link / broken) with confirm-or-reject for suggestions and a 1-click manual re-link flow that updates the existing event in place (preserving its ID and analytics history).

**Tech Stack:** PHP 7.4+ (WordPress plugin, namespace `EpicTracking`), vanilla JS in IIFE (no build step), MySQL via `$wpdb`, `dbDelta()` for schema migration. No new dependencies.

**Spec:** `docs/superpowers/specs/2026-05-05-event-fingerprint-relinking-design.md`

---

## Testing strategy

This plugin has no existing test infrastructure (no PHPUnit, no JS test runner). Adding one is out of scope for this feature. Instead:

- **Pure JS modules** (filter, normalizer, fingerprint capture, resolver) live in clearly bounded `// === module: xxx ===` sections inside `assets/js/visual-mode.js` and are exposed via `window.__epictr_debug` only when `?epictr_visual_mode=1&debug=1`. Each task that introduces a pure function includes a **Manual verification** step with copy-pasteable browser-console snippets that exercise the function with concrete inputs and assert outputs.
- **PHP/database changes** verified via WP-CLI (`wp db query`) or by direct admin-UI interaction.
- **UI flows** (status badges, banner, confirm/reject, manual re-link) verified by clicking through visual mode in a browser.

Each task ends with a concrete verification command so the engineer knows when it's done.

## File map

| File | Role |
|---|---|
| `src/Database.php` | Add `fingerprint` column to schema, bump `DB_VERSION`, add fingerprint-aware getters/setters |
| `src/VisualMode.php` | Accept fingerprint in save/update, add re-link and backfill AJAX endpoints, return fingerprint in get-page-events |
| `assets/js/visual-mode.js` | Capture fingerprint at save, status detection on load, resolver, status UI, confirm/reject, manual re-link |
| `assets/css/visual-mode.css` | Status badge + banner styles |

No new files. The existing `visual-mode.js` already contains all visual-editor JS — keeping pure-function modules in clearly delimited sections within that file avoids enqueue/dependency boilerplate.

---

## Task 1: Add `fingerprint` column to `epictr_events`

**Files:**
- Modify: `src/Database.php` (lines 11, 86-97)

- [ ] **Step 1: Bump DB_VERSION**

In `src/Database.php`, change:

```php
const DB_VERSION = '1.3.0';
```

to:

```php
const DB_VERSION = '1.6.0';
```

- [ ] **Step 2: Add `fingerprint` column to the events table CREATE TABLE statement**

In `src/Database.php`, find the events-table CREATE in `createTables()` (around line 86) and insert the new column between `event_type` and `created_at`:

```php
$sql = "CREATE TABLE {$wpdb->prefix}epictr_events (
    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
    page_url varchar(500) NOT NULL,
    selector varchar(500) NOT NULL,
    reference_name varchar(255) NOT NULL,
    event_tag varchar(100) NOT NULL,
    event_type varchar(50) NOT NULL DEFAULT 'click',
    fingerprint longtext NULL,
    created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY page_url (page_url(191))
) $charset;
```

- [ ] **Step 3: Manually verify migration runs**

In a WP test site with the plugin loaded, visit any page once. Then in the WP DB:

```bash
wp db query "DESCRIBE wp_epictr_events" --skip-column-names
```

Expected: a row showing `fingerprint  longtext  YES  NULL`. Also:

```bash
wp option get epictr_db_version
```

Expected: `1.6.0`.

- [ ] **Step 4: Commit**

```bash
git add src/Database.php
git commit -m "feat: add fingerprint column to epictr_events table"
```

---

## Task 2: Database getters/setters for fingerprint

**Files:**
- Modify: `src/Database.php` (lines 138-186)

- [ ] **Step 1: Update `getEventsForPage` to include fingerprint**

The existing query is `SELECT * FROM …` so the new column comes through automatically. No change needed to the query itself. Verify by reading `getEventsForPage` (around line 138) — `SELECT *` already covers it.

- [ ] **Step 2: Extend `saveEvent` to accept and persist fingerprint**

Replace the existing `saveEvent` method (around line 151):

```php
public static function saveEvent(array $data): int
{
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->insert("{$wpdb->prefix}epictr_events", [
        'page_url'       => $data['page_url'],
        'selector'       => $data['selector'],
        'reference_name' => $data['reference_name'],
        'event_tag'      => $data['event_tag'],
        'event_type'     => $data['event_type'] ?? 'click',
        'fingerprint'    => isset($data['fingerprint']) ? $data['fingerprint'] : null,
    ]);
    return (int) $wpdb->insert_id;
}
```

- [ ] **Step 3: Extend `updateEvent` to accept fingerprint**

Replace the existing `updateEvent` method (around line 165):

```php
public static function updateEvent(int $id, array $data): bool
{
    global $wpdb;
    $update = [];
    foreach (['reference_name', 'event_tag', 'selector', 'fingerprint'] as $field) {
        if (array_key_exists($field, $data)) {
            $update[$field] = $data[$field];
        }
    }
    if (empty($update)) {
        return false;
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return (bool) $wpdb->update("{$wpdb->prefix}epictr_events", $update, ['id' => $id]);
}
```

- [ ] **Step 4: Verify**

In the visual editor, save a new event. Then:

```bash
wp db query "SELECT id, selector, fingerprint FROM wp_epictr_events ORDER BY id DESC LIMIT 1"
```

Expected: the fingerprint column shows `NULL` (since visual-mode.js is not yet sending it — that comes in Task 5).

- [ ] **Step 5: Commit**

```bash
git add src/Database.php
git commit -m "feat: persist fingerprint via saveEvent and updateEvent"
```

---

## Task 3: AJAX endpoints for backfill and re-link

**Files:**
- Modify: `src/VisualMode.php` (lines 17-24, 77-117)

- [ ] **Step 1: Register the two new AJAX actions**

In `VisualMode::init()` (around line 12), append two `add_action` calls:

```php
public static function init(): void
{
    if (!is_admin() && !wp_doing_ajax()) {
        add_action('admin_bar_menu', [self::class, 'addAdminBarButton'], 100);
    }

    add_action('wp_enqueue_scripts', [self::class, 'maybeEnqueueVisualMode']);

    add_action('wp_ajax_epictr_save_event', [self::class, 'handleSaveEvent']);
    add_action('wp_ajax_epictr_update_event', [self::class, 'handleUpdateEvent']);
    add_action('wp_ajax_epictr_delete_event', [self::class, 'handleDeleteEvent']);
    add_action('wp_ajax_epictr_get_page_events', [self::class, 'handleGetPageEvents']);
    add_action('wp_ajax_epictr_relink_event', [self::class, 'handleRelinkEvent']);
    add_action('wp_ajax_epictr_backfill_fingerprint', [self::class, 'handleBackfillFingerprint']);
}
```

- [ ] **Step 2: Update `handleSaveEvent` to accept a fingerprint payload**

Replace the existing `handleSaveEvent` (around line 77):

```php
public static function handleSaveEvent(): void
{
    check_ajax_referer('epictr_visual_mode', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(__('Unauthorized', 'epic-tracking'), 403);
        return;
    }

    $fingerprint = self::sanitizeFingerprintPayload($_POST['fingerprint'] ?? null);

    $id = Database::saveEvent([
        'page_url'       => sanitize_text_field(wp_unslash($_POST['page_url'] ?? '')),
        'selector'       => sanitize_text_field(wp_unslash($_POST['selector'] ?? '')),
        'reference_name' => sanitize_text_field(wp_unslash($_POST['reference_name'] ?? '')),
        'event_tag'      => sanitize_text_field(wp_unslash($_POST['event_tag'] ?? '')),
        'event_type'     => 'click',
        'fingerprint'    => $fingerprint,
    ]);

    wp_send_json_success(['id' => $id]);
}
```

- [ ] **Step 3: Add the `sanitizeFingerprintPayload` helper**

Add this private method to the `VisualMode` class:

```php
/**
 * Validates that a posted fingerprint string is well-formed JSON under
 * a reasonable size cap, then returns the canonicalized JSON. Returns
 * null for empty/invalid input.
 */
private static function sanitizeFingerprintPayload($raw): ?string
{
    if ($raw === null || $raw === '') {
        return null;
    }
    $raw = wp_unslash($raw);
    if (!is_string($raw) || strlen($raw) > 8192) {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return null;
    }
    $reEncoded = wp_json_encode($decoded);
    return is_string($reEncoded) ? $reEncoded : null;
}
```

- [ ] **Step 4: Add `handleRelinkEvent`**

This endpoint preserves the event row's `id`, `event_tag`, `reference_name`, and `created_at` while updating only `selector` and `fingerprint`. That preserves the FK relationship with `epictr_event_log` rows so analytics history survives.

```php
public static function handleRelinkEvent(): void
{
    check_ajax_referer('epictr_visual_mode', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(__('Unauthorized', 'epic-tracking'), 403);
        return;
    }

    $id = absint(wp_unslash($_POST['id'] ?? 0));
    $selector = sanitize_text_field(wp_unslash($_POST['selector'] ?? ''));
    $fingerprint = self::sanitizeFingerprintPayload($_POST['fingerprint'] ?? null);

    if (!$id || $selector === '') {
        wp_send_json_error(__('Missing event ID or selector', 'epic-tracking'), 400);
        return;
    }

    Database::updateEvent($id, [
        'selector'    => $selector,
        'fingerprint' => $fingerprint,
    ]);

    wp_send_json_success();
}
```

- [ ] **Step 5: Add `handleBackfillFingerprint`**

```php
public static function handleBackfillFingerprint(): void
{
    check_ajax_referer('epictr_visual_mode', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(__('Unauthorized', 'epic-tracking'), 403);
        return;
    }

    $id = absint(wp_unslash($_POST['id'] ?? 0));
    $fingerprint = self::sanitizeFingerprintPayload($_POST['fingerprint'] ?? null);

    if (!$id || $fingerprint === null) {
        wp_send_json_error(__('Missing event ID or fingerprint', 'epic-tracking'), 400);
        return;
    }

    Database::updateEvent($id, [
        'fingerprint' => $fingerprint,
    ]);

    wp_send_json_success();
}
```

- [ ] **Step 6: Verify routes are registered**

In a logged-in admin browser session:

```js
fetch(ajaxurl, {method:'POST', body: new URLSearchParams({action:'epictr_relink_event'})}).then(r=>r.text()).then(console.log)
```

Expected: a JSON error response (`{"success":false,"data":{"message":"…"}}` or similar). A 0/404 would mean the route isn't registered.

- [ ] **Step 7: Commit**

```bash
git add src/VisualMode.php
git commit -m "feat: add relink and backfill fingerprint AJAX endpoints"
```

---

## Task 4: JS — generated-pattern filter and text normalizer (pure functions)

**Files:**
- Modify: `assets/js/visual-mode.js` (top of IIFE, after line 6)

- [ ] **Step 1: Add the module section near the top of the IIFE**

After the variable declarations at the top of `visual-mode.js` (around line 16), add a clearly delimited section:

```javascript
// === module: text normalization & generated-pattern filter ===

function normalizeText(s) {
    if (s == null) return null;
    var t = String(s).toLowerCase().replace(/\s+/g, ' ').trim();
    // strip leading/trailing punctuation, keep internal
    t = t.replace(/^[\s.,!?…→\-–—:;]+|[\s.,!?…→\-–—:;]+$/g, '');
    return t === '' ? null : t;
}

function isGeneratedToken(value) {
    if (typeof value !== 'string' || value === '') return false;
    // hex run of 6+
    if (/[a-f0-9]{6,}/i.test(value)) return true;
    // ends with -ddd or _ddd
    if (/[_-]\d{3,}$/.test(value)) return true;
    // UUID-like
    if (/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}/i.test(value)) return true;
    // Elementor instance pattern (without hash already covered by rule 1, but
    // catch the literal 'elementor-element-' + numeric/short)
    if (/^elementor-element-[a-z0-9-]+$/i.test(value) && /\d/.test(value)) return true;
    if (/^elementor-repeater-item-/i.test(value)) return true;
    return false;
}

function filterStableClasses(classList) {
    var out = [];
    for (var i = 0; i < classList.length; i++) {
        if (!isGeneratedToken(classList[i])) {
            out.push(classList[i]);
        }
    }
    return out;
}

function filterStableDataAttrs(el) {
    var out = {};
    if (!el || !el.attributes) return out;
    for (var i = 0; i < el.attributes.length; i++) {
        var a = el.attributes[i];
        if (a.name.indexOf('data-') !== 0) continue;
        if (a.name === 'data-epictr-id') continue;
        if (isGeneratedToken(a.value)) continue;
        out[a.name] = a.value;
    }
    return out;
}
```

- [ ] **Step 2: Expose the functions for debugging**

At the bottom of the IIFE, just before the closing `})();`, add (or extend if it already exists) a debug export:

```javascript
// Debug exports (only when ?debug=1 in URL)
if (location.search.indexOf('debug=1') !== -1) {
    window.__epictr_debug = window.__epictr_debug || {};
    window.__epictr_debug.normalizeText = normalizeText;
    window.__epictr_debug.isGeneratedToken = isGeneratedToken;
    window.__epictr_debug.filterStableClasses = filterStableClasses;
    window.__epictr_debug.filterStableDataAttrs = filterStableDataAttrs;
}
```

- [ ] **Step 3: Manual verification**

Open visual mode with `?epictr_visual_mode=1&debug=1`. In the browser console:

```javascript
var d = window.__epictr_debug;

console.assert(d.normalizeText('  Order   today!  ') === 'order today', 'normalize collapse+strip');
console.assert(d.normalizeText('') === null, 'normalize empty -> null');
console.assert(d.normalizeText('   ') === null, 'normalize whitespace-only -> null');
console.assert(d.normalizeText('Foo Bar') === 'foo bar', 'normalize case');

console.assert(d.isGeneratedToken('elementor-element-3a4b5c6d') === true, 'gen: hex');
console.assert(d.isGeneratedToken('elementor-button') === false, 'stable: elementor-button');
console.assert(d.isGeneratedToken('wp-block-button') === false, 'stable: wp-block-button');
console.assert(d.isGeneratedToken('wp-block-button-3a4b5c') === true, 'gen: wp-block hash');
console.assert(d.isGeneratedToken('elementor-repeater-item-15') === true, 'gen: repeater');
console.assert(d.isGeneratedToken('post-1234') === true, 'gen: trailing digits');
console.assert(d.isGeneratedToken('cta-primary') === false, 'stable: semantic');
console.assert(d.isGeneratedToken('ed5b8e07-3e3b-4e9c-9c7c-9d2c8e7c5e4f') === true, 'gen: UUID');

console.log('PASS');
```

Expected output: `PASS` with no failed assertions.

- [ ] **Step 4: Commit**

```bash
git add assets/js/visual-mode.js
git commit -m "feat(visual-mode): add text normalizer and generated-token filter"
```

---

## Task 5: JS — section-heading extraction (pure function)

**Files:**
- Modify: `assets/js/visual-mode.js` (after the previous module section)

- [ ] **Step 1: Add the section-heading module**

Add immediately after the previous module section:

```javascript
// === module: section heading extraction ===

var SECTION_ROOT_SELECTORS = [
    'section', 'article', 'aside', 'header', 'footer', 'main', 'nav',
    '[role="region"]', '[role="article"]', '[role="navigation"]',
    '[data-element_type="section"]'
];
var SECTION_ROOT_SELECTOR = SECTION_ROOT_SELECTORS.join(',');

function findSectionHeading(el) {
    if (!el) return { text: null, level: null };

    // Strategy 1: nearest section root, find first h1-h6 within it.
    var root = el.closest(SECTION_ROOT_SELECTOR);
    if (root) {
        var h = root.querySelector('h1,h2,h3,h4,h5,h6');
        if (h && h !== el && !h.contains(el)) {
            return {
                text: (h.textContent || '').trim(),
                level: parseInt(h.tagName.charAt(1), 10),
            };
        }
    }

    // Strategy 2: nearest preceding heading in document order.
    // Walk up parents collecting previous-sibling-headings.
    var current = el;
    while (current && current !== document.body) {
        var sibling = current.previousElementSibling;
        while (sibling) {
            if (/^H[1-6]$/.test(sibling.tagName)) {
                return {
                    text: (sibling.textContent || '').trim(),
                    level: parseInt(sibling.tagName.charAt(1), 10),
                };
            }
            // also check inside the sibling
            var inner = sibling.querySelector('h1,h2,h3,h4,h5,h6');
            if (inner) {
                return {
                    text: (inner.textContent || '').trim(),
                    level: parseInt(inner.tagName.charAt(1), 10),
                };
            }
            sibling = sibling.previousElementSibling;
        }
        current = current.parentElement;
    }

    return { text: null, level: null };
}
```

- [ ] **Step 2: Add to debug exports**

In the debug export block, append:

```javascript
window.__epictr_debug.findSectionHeading = findSectionHeading;
```

- [ ] **Step 3: Manual verification**

Open visual mode (`?epictr_visual_mode=1&debug=1`) on a page that has a `<section>` containing an `<h2>` and a button. In the console:

```javascript
var btn = document.querySelector('button, .wp-block-button__link, .elementor-button');
console.log('button:', btn);
console.log('heading:', window.__epictr_debug.findSectionHeading(btn));
// Expected: { text: '<the h2 text>', level: 2 }
```

If the page has no clear section, the function falls back to the nearest preceding heading — verify that produces a sensible result for a few elements at different positions on the page.

- [ ] **Step 4: Commit**

```bash
git add assets/js/visual-mode.js
git commit -m "feat(visual-mode): add section heading extractor"
```

---

## Task 6: JS — fingerprint capture (pure function)

**Files:**
- Modify: `assets/js/visual-mode.js` (after the previous module section)

- [ ] **Step 1: Add the fingerprint-capture module**

```javascript
// === module: fingerprint capture ===

var FINGERPRINT_SCHEMA_VERSION = 1;

function getHrefPath(href) {
    if (!href) return null;
    try {
        var u = new URL(href, location.href);
        var p = u.pathname || '';
        if (u.search) p += u.search;
        return p;
    } catch (e) {
        return null;
    }
}

function getImgSrcBasename(src) {
    if (!src) return null;
    try {
        var u = new URL(src, location.href);
        var path = u.pathname || '';
        var name = path.split('/').pop();
        // strip query already done by pathname
        return name || null;
    } catch (e) {
        return null;
    }
}

function findWidgetType(el) {
    var w = el.closest('[data-widget_type]');
    return w ? w.getAttribute('data-widget_type') : null;
}

function findBlockName(el) {
    var b = el.closest('[data-block]');
    return b ? b.getAttribute('data-block') : null;
}

function findPositionInSection(el) {
    var root = el.closest(SECTION_ROOT_SELECTOR) || document.body;
    var same = root.querySelectorAll(el.tagName.toLowerCase());
    for (var i = 0; i < same.length; i++) {
        if (same[i] === el) return i;
    }
    return 0;
}

function captureFingerprint(el) {
    if (!el) return null;

    var tag = el.tagName.toLowerCase();
    var rawText = (el.textContent || '').trim();
    var heading = findSectionHeading(el);

    var fp = {
        schema_version: FINGERPRINT_SCHEMA_VERSION,
        tag: tag,
        text: rawText.length > 200 ? rawText.slice(0, 200) : rawText,
        text_normalized: normalizeText(rawText),
        href_path: tag === 'a' ? getHrefPath(el.getAttribute('href')) : null,
        aria_label: el.getAttribute('aria-label') || null,
        role: el.getAttribute('role') || null,
        alt: tag === 'img' ? (el.getAttribute('alt') || null) : null,
        img_src_basename: tag === 'img' ? getImgSrcBasename(el.getAttribute('src')) : null,
        form_name: (tag === 'input' || tag === 'select' || tag === 'textarea') ? (el.getAttribute('name') || null) : null,
        form_type: tag === 'input' ? (el.getAttribute('type') || null) : null,
        widget_type: findWidgetType(el),
        block_name: findBlockName(el),
        stable_classes: filterStableClasses(el.classList),
        stable_data_attrs: filterStableDataAttrs(el),
        section_heading: heading.text,
        section_heading_normalized: normalizeText(heading.text),
        section_heading_level: heading.level,
        position_in_section: findPositionInSection(el),
    };

    return fp;
}
```

- [ ] **Step 2: Add to debug exports**

```javascript
window.__epictr_debug.captureFingerprint = captureFingerprint;
window.__epictr_debug.getHrefPath = getHrefPath;
```

- [ ] **Step 3: Manual verification**

Open visual mode (`?epictr_visual_mode=1&debug=1`). In the console, with a button visible on the page:

```javascript
var btn = document.querySelector('a, button');
var fp = window.__epictr_debug.captureFingerprint(btn);
console.log(JSON.stringify(fp, null, 2));

console.assert(fp.schema_version === 1, 'schema version');
console.assert(typeof fp.tag === 'string', 'tag captured');
console.assert(fp.text_normalized != null || fp.aria_label != null || fp.alt != null || fp.href_path != null,
    'has at least one tier-A signal');
console.assert(Array.isArray(fp.stable_classes), 'stable_classes is array');
console.log('PASS');
```

Expected: PASS, plus a sane-looking JSON dump (text matches what's visible, href_path is clean, stable_classes excludes any hash classes).

Test on a page with an Elementor button to confirm `widget_type` is captured (e.g. `'button.default'`).

- [ ] **Step 4: Commit**

```bash
git add assets/js/visual-mode.js
git commit -m "feat(visual-mode): add fingerprint capture"
```

---

## Task 7: Send fingerprint when saving a new event

**Files:**
- Modify: `assets/js/visual-mode.js` (around line 173-191, the `onClick` and `saveEvent` functions)

- [ ] **Step 1: Cache the captured fingerprint when an element is selected**

Find `onClick` (around line 173). Add a module-level state variable near the top of the IIFE (next to the other `var` declarations around line 7-15):

```javascript
var pendingFingerprint = null;
```

Then in `onClick`, after computing `selector`, also capture the fingerprint:

```javascript
function onClick(e) {
    if (isSidebarElement(e.target)) return;

    e.preventDefault();
    e.stopPropagation();
    e.stopImmediatePropagation();

    var selector = generateSelector(e.target);
    pendingFingerprint = captureFingerprint(e.target);
    selectorInput.value = selector;
    referenceInput.value = '';
    eventTagInput.value = '';
    eventForm.style.display = 'block';
    referenceInput.focus();

    stopSelecting();

    return false;
}
```

- [ ] **Step 2: Send fingerprint with `epictr_save_event`**

In `saveEvent` (around line 254), add the fingerprint to the form data:

```javascript
formData.append('action', 'epictr_save_event');
formData.append('nonce', config.nonce);
formData.append('page_url', config.pageUrl);
formData.append('selector', selector);
formData.append('reference_name', referenceName);
formData.append('event_tag', eventTag);
if (pendingFingerprint) {
    formData.append('fingerprint', JSON.stringify(pendingFingerprint));
}
```

After the success branch (where `eventForm.style.display = 'none';` lives), clear `pendingFingerprint = null;`.

- [ ] **Step 3: Verify fingerprint is persisted**

In the visual editor, save a new event by clicking a real button. Then:

```bash
wp db query "SELECT id, selector, LEFT(fingerprint, 200) FROM wp_epictr_events ORDER BY id DESC LIMIT 1"
```

Expected: `fingerprint` column shows a JSON snippet starting with `{"schema_version":1,"tag":"…"`.

- [ ] **Step 4: Commit**

```bash
git add assets/js/visual-mode.js
git commit -m "feat(visual-mode): send fingerprint when saving new events"
```

---

## Task 8: Status detection on event load (querySelectorAll-based)

**Files:**
- Modify: `assets/js/visual-mode.js` (around line 89-139, `loadEvents` and `renderEvents`)

- [ ] **Step 1: Add a helper that classifies status per event**

Add this near the other module sections in `visual-mode.js`:

```javascript
// === module: per-event status ===

function classifyEventStatus(event) {
    // event = row from DB (id, selector, fingerprint, …)
    var matches;
    try {
        matches = document.querySelectorAll(event.selector);
    } catch (e) {
        return { status: 'broken', element: null, matchCount: 0, error: e.message };
    }

    if (matches.length === 1) {
        return { status: 'healthy', element: matches[0], matchCount: 1 };
    }
    if (matches.length > 1) {
        // out-of-scope: ambiguous selector. For now treat as healthy
        // (frontend tracker binds to all matches via existing data-epictr-id mechanism).
        return { status: 'healthy', element: matches[0], matchCount: matches.length };
    }
    return { status: 'broken', element: null, matchCount: 0 };
}
```

- [ ] **Step 2: Update `renderEvents` to compute and surface status**

Replace `renderEvents` (around line 104):

```javascript
function renderEvents(events) {
    if (!events || events.length === 0) {
        eventsContainer.innerHTML = '<p class="epictr-no-events">No events configured for this page.</p>';
        return;
    }

    var brokenCount = 0;
    var html = '';
    events.forEach(function (evt) {
        var status = classifyEventStatus(evt);
        evt.__status = status; // stash for later actions
        if (status.status === 'broken') brokenCount++;

        var statusBadge = status.status === 'healthy'
            ? '<span class="epictr-event-status epictr-status-healthy" title="Linked"></span>'
            : '<span class="epictr-event-status epictr-status-broken" title="Selector matches no element on this page"></span>';

        var actions = '<button class="epictr-btn epictr-btn-sm epictr-highlight-event" data-selector="' + escAttr(evt.selector) + '"><span class="dashicons dashicons-visibility"></span> Highlight</button>'
            + '<button class="epictr-btn epictr-btn-sm epictr-btn-danger epictr-delete-event" data-id="' + evt.id + '"><span class="dashicons dashicons-trash"></span> Delete</button>';

        if (status.status === 'broken') {
            actions = '<button class="epictr-btn epictr-btn-sm epictr-relink-manual" data-id="' + evt.id + '"><span class="dashicons dashicons-randomize"></span> Re-link</button>'
                + '<button class="epictr-btn epictr-btn-sm epictr-btn-danger epictr-delete-event" data-id="' + evt.id + '"><span class="dashicons dashicons-trash"></span> Delete</button>';
        }

        html += '<div class="epictr-event-item epictr-event-' + status.status + '" data-event-id="' + evt.id + '">'
            + '<div class="epictr-event-item-header">'
            + statusBadge
            + '<span class="epictr-event-item-name">' + escHtml(evt.reference_name) + '</span>'
            + '<span class="epictr-event-item-tag">' + escHtml(evt.event_tag) + '</span>'
            + '</div>'
            + '<div class="epictr-event-item-selector">' + escHtml(evt.selector) + '</div>'
            + '<div class="epictr-event-item-actions">' + actions + '</div>'
            + '</div>';
    });
    eventsContainer.innerHTML = html;

    renderBanner(brokenCount, events.length);

    // Bind delete buttons
    eventsContainer.querySelectorAll('.epictr-delete-event').forEach(function (btn) {
        btn.addEventListener('click', function () {
            deleteEvent(parseInt(this.getAttribute('data-id')), this);
        });
    });

    // Bind highlight buttons
    eventsContainer.querySelectorAll('.epictr-highlight-event').forEach(function (btn) {
        btn.addEventListener('click', function () {
            highlightElement(this.getAttribute('data-selector'));
        });
    });

    // Bind manual re-link buttons
    eventsContainer.querySelectorAll('.epictr-relink-manual').forEach(function (btn) {
        btn.addEventListener('click', function () {
            startManualRelink(parseInt(this.getAttribute('data-id')));
        });
    });
}

function renderBanner(brokenCount, total) {
    var existing = document.getElementById('epictr-banner');
    if (existing) existing.remove();

    if (brokenCount === 0) return;

    var banner = document.createElement('div');
    banner.id = 'epictr-banner';
    banner.className = 'epictr-banner epictr-banner-warning';
    banner.textContent = brokenCount + ' of ' + total + ' event' + (total === 1 ? '' : 's') + ' on this page need attention.';

    var content = document.querySelector('.epictr-sidebar-content');
    if (content) content.insertBefore(banner, content.firstChild);
}
```

- [ ] **Step 3: Stub the manual re-link entry point**

Add a placeholder for now (the full implementation is Task 11):

```javascript
function startManualRelink(eventId) {
    alert('Manual re-link for event ' + eventId + ' — implementation in Task 11.');
}
```

- [ ] **Step 4: Verify**

In a test site:
1. Save an event on a button.
2. Open the browser DevTools and manually run `document.querySelector('<the selector>').remove()` to simulate the element being gone.
3. Reload visual mode (the events list re-fetches via AJAX).

Expected: the event card has a red status dot, shows "Re-link" instead of "Highlight", and a yellow banner appears at the top of the sidebar.

- [ ] **Step 5: Commit**

```bash
git add assets/js/visual-mode.js
git commit -m "feat(visual-mode): detect and surface broken events with banner and re-link button"
```

---

## Task 9: CSS for status badges and banner

**Files:**
- Modify: `assets/css/visual-mode.css` (append at end)

- [ ] **Step 1: Append the status styles**

```css
/* Event status badges */
.epictr-event-status {
    display: inline-block;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    margin-right: 6px;
    vertical-align: middle;
}
.epictr-status-healthy {
    background: #46b450;
}
.epictr-status-broken {
    background: #dc3232;
}
.epictr-status-suggested {
    background: #f0b849;
}

.epictr-event-item.epictr-event-broken {
    border-left: 3px solid #dc3232;
}
.epictr-event-item.epictr-event-suggested {
    border-left: 3px solid #f0b849;
}

/* Banner */
.epictr-banner {
    padding: 10px 12px;
    margin: 0 0 12px 0;
    border-radius: 4px;
    font-size: 13px;
    line-height: 1.4;
}
.epictr-banner-warning {
    background: #fff3cd;
    color: #856404;
    border: 1px solid #ffe69c;
}

/* Suggested re-link card */
.epictr-relink-suggestion {
    background: #fffbe6;
    border: 1px solid #ffe69c;
    border-radius: 4px;
    padding: 8px 10px;
    margin-top: 8px;
    font-size: 12px;
}
.epictr-relink-suggestion-actions {
    margin-top: 6px;
    display: flex;
    gap: 6px;
}
```

- [ ] **Step 2: Verify visually**

Reload visual mode on the page from Task 8. The badge dots should be visible and colored, the banner should be a soft yellow with darker text, and broken event cards should have a red left border.

- [ ] **Step 3: Commit**

```bash
git add assets/css/visual-mode.css
git commit -m "feat(visual-mode): add status badge and banner styles"
```

---

## Task 10: Resolver — candidate generation, filter, and tier classification (pure function)

**Files:**
- Modify: `assets/js/visual-mode.js` (after the per-event status module)

- [ ] **Step 1: Add Dice coefficient and the resolver**

```javascript
// === module: resolver ===

var COMPATIBLE_TAGS = {
    'a': ['a', 'button'],
    'button': ['button', 'a', 'input'],
    'input': ['input', 'textarea', 'select'],
    'img': ['img']
};

function compatibleTagSet(tag) {
    return COMPATIBLE_TAGS[tag] || [tag];
}

function diceCoefficient(a, b) {
    if (!a || !b) return 0;
    if (a === b) return 1;
    if (a.length < 2 || b.length < 2) return 0;
    var bigrams = function (s) {
        var out = [];
        for (var i = 0; i < s.length - 1; i++) out.push(s.substr(i, 2));
        return out;
    };
    var ba = bigrams(a);
    var bb = bigrams(b);
    var bbCopy = bb.slice();
    var hits = 0;
    for (var i = 0; i < ba.length; i++) {
        var idx = bbCopy.indexOf(ba[i]);
        if (idx !== -1) {
            hits++;
            bbCopy.splice(idx, 1);
        }
    }
    return (2 * hits) / (ba.length + bb.length);
}

function tierAMatches(saved, candidate) {
    var hits = [];
    if (saved.text_normalized && candidate.text_normalized && saved.text_normalized === candidate.text_normalized) {
        hits.push('text');
    }
    if (saved.href_path && candidate.href_path && saved.href_path === candidate.href_path) {
        hits.push('href');
    }
    if (saved.aria_label && candidate.aria_label && saved.aria_label === candidate.aria_label) {
        hits.push('aria_label');
    }
    if (saved.alt && candidate.alt && saved.alt === candidate.alt) {
        hits.push('alt');
    }
    if (saved.img_src_basename && candidate.img_src_basename && saved.img_src_basename === candidate.img_src_basename) {
        hits.push('img_src');
    }
    if (saved.widget_type && candidate.widget_type && saved.widget_type === candidate.widget_type) {
        hits.push('widget_type');
    }
    if (saved.block_name && candidate.block_name && saved.block_name === candidate.block_name) {
        hits.push('block_name');
    }
    if (saved.form_name && candidate.form_name && saved.form_name === candidate.form_name &&
        saved.form_type === candidate.form_type) {
        hits.push('form');
    }
    return hits;
}

function tierBMatches(saved, candidate) {
    var hits = [];
    if (saved.tag && candidate.tag && saved.tag === candidate.tag) hits.push('tag_exact');
    if (saved.role && candidate.role && saved.role === candidate.role) hits.push('role');
    if (saved.section_heading_normalized && candidate.section_heading_normalized &&
        saved.section_heading_normalized === candidate.section_heading_normalized) {
        hits.push('section_heading');
    }
    // class overlap (any one stable class shared)
    if (saved.stable_classes && candidate.stable_classes) {
        for (var i = 0; i < saved.stable_classes.length; i++) {
            if (candidate.stable_classes.indexOf(saved.stable_classes[i]) !== -1) {
                hits.push('class:' + saved.stable_classes[i]);
                break;
            }
        }
    }
    if (saved.position_in_section != null && candidate.position_in_section != null &&
        saved.position_in_section === candidate.position_in_section) {
        hits.push('position');
    }
    return hits;
}

function isTextFuzzyMatch(saved, candidate) {
    if (!saved.text_normalized || !candidate.text_normalized) return false;
    return diceCoefficient(saved.text_normalized, candidate.text_normalized) >= 0.75;
}

/**
 * Returns 'high' | 'medium' | 'none' for a single candidate vs saved fingerprint,
 * given the page-wide context (used to evaluate uniqueness for tier-high text rule).
 */
function evaluateConfidence(saved, candidate, allCandidates) {
    var aHits = tierAMatches(saved, candidate);
    var bHits = tierBMatches(saved, candidate);
    var tagMatch = bHits.indexOf('tag_exact') !== -1;

    // High tier rules (any one is sufficient)
    if (aHits.indexOf('href') !== -1 && tagMatch && bHits.indexOf('section_heading') !== -1) return 'high';
    if (aHits.indexOf('aria_label') !== -1 && tagMatch) return 'high';
    if (aHits.indexOf('img_src') !== -1 && aHits.indexOf('alt') !== -1) return 'high';
    if (aHits.indexOf('widget_type') !== -1 && aHits.indexOf('text') !== -1) return 'high';
    if (aHits.indexOf('widget_type') !== -1 && aHits.indexOf('href') !== -1) return 'high';
    if (aHits.indexOf('text') !== -1 && tagMatch) {
        // unique text+tag on the page?
        var sameTextTag = allCandidates.filter(function (c) {
            return c.fp.tag === candidate.tag && c.fp.text_normalized === candidate.text_normalized;
        });
        if (sameTextTag.length === 1) return 'high';
    }

    // Medium tier
    if (isTextFuzzyMatch(saved, candidate) && bHits.indexOf('section_heading') !== -1 && tagMatch) return 'medium';
    if (aHits.indexOf('href') !== -1 && tagMatch) return 'medium';
    if (aHits.indexOf('widget_type') !== -1 && tagMatch) return 'medium';
    if (bHits.length >= 3 && tagMatch) return 'medium';

    return 'none';
}

/**
 * Run the resolver against the saved fingerprint and return the top suggestion(s).
 *   Returns: { tier, candidates: [{ element, fp, reasons, confidence }] }
 *   - tier   : 'high' | 'medium' | 'none'
 *   - candidates: only those at the top tier, sorted by total signal count desc
 */
function resolveCandidates(savedFingerprint, root) {
    if (!savedFingerprint || !savedFingerprint.tag) {
        return { tier: 'none', candidates: [] };
    }
    root = root || document.body;
    var savedTag = savedFingerprint.tag;
    var tagSet = compatibleTagSet(savedTag);

    // Generate candidate elements
    var elements = [];
    tagSet.forEach(function (t) {
        var nodes = root.querySelectorAll(t);
        for (var i = 0; i < nodes.length; i++) {
            elements.push(nodes[i]);
        }
    });
    // Dedupe (when overlapping selectors match same element)
    var seen = new Set();
    elements = elements.filter(function (el) {
        if (seen.has(el)) return false;
        seen.add(el);
        return true;
    });

    var candidates = elements.map(function (el) {
        return { element: el, fp: captureFingerprint(el) };
    });

    // Hard filter: at least one tier-A match OR tag + 2+ tier-B
    candidates = candidates.filter(function (c) {
        var a = tierAMatches(savedFingerprint, c.fp);
        var b = tierBMatches(savedFingerprint, c.fp);
        if (a.length >= 1) return true;
        if (b.indexOf('tag_exact') !== -1 && b.length >= 3) return true; // tag + 2 others
        return false;
    });

    // Score and tier each
    candidates = candidates.map(function (c) {
        var tier = evaluateConfidence(savedFingerprint, c.fp, candidates);
        var aHits = tierAMatches(savedFingerprint, c.fp);
        var bHits = tierBMatches(savedFingerprint, c.fp);
        return {
            element: c.element,
            fp: c.fp,
            tier: tier,
            score: aHits.length * 10 + bHits.length, // tiebreaker
            reasons: aHits.concat(bHits),
        };
    });

    // Pick top tier
    var hasHigh = candidates.some(function (c) { return c.tier === 'high'; });
    var hasMedium = !hasHigh && candidates.some(function (c) { return c.tier === 'medium'; });
    var topTier = hasHigh ? 'high' : (hasMedium ? 'medium' : 'none');

    var top = candidates.filter(function (c) { return c.tier === topTier; });
    top.sort(function (x, y) { return y.score - x.score; });

    return { tier: topTier, candidates: top };
}
```

- [ ] **Step 2: Add to debug exports**

```javascript
window.__epictr_debug.diceCoefficient = diceCoefficient;
window.__epictr_debug.evaluateConfidence = evaluateConfidence;
window.__epictr_debug.resolveCandidates = resolveCandidates;
```

- [ ] **Step 3: Manual verification**

In the console of a page with at least one button:

```javascript
var d = window.__epictr_debug;

// Dice
console.assert(d.diceCoefficient('night', 'nacht') > 0 && d.diceCoefficient('night', 'nacht') < 0.5, 'low fuzzy');
console.assert(d.diceCoefficient('buy now', 'buy now') === 1, 'identical');
console.assert(d.diceCoefficient('buy now', 'buy today') >= 0.4, 'partial');

// Resolver: capture a real button, then resolve against itself
var btn = document.querySelector('a, button');
var fp = d.captureFingerprint(btn);
var res = d.resolveCandidates(fp);
console.log('tier:', res.tier, 'count:', res.candidates.length);
console.assert(res.tier === 'high', 'self-resolve should be high');
console.assert(res.candidates[0].element === btn, 'top candidate should be the same element');

// Resolver: alter the saved selector path won't matter, only fingerprint matters.
// Mutate the page: rename the class on the button to break selector; resolver should still work.
btn.classList.add('foo-' + Date.now());
var res2 = d.resolveCandidates(fp);
console.assert(res2.tier === 'high' && res2.candidates[0].element === btn, 'class change does not affect fingerprint resolver');

console.log('PASS');
```

Expected: PASS.

- [ ] **Step 4: Commit**

```bash
git add assets/js/visual-mode.js
git commit -m "feat(visual-mode): add fingerprint resolver with tiered confidence"
```

---

## Task 11: Wire resolver into broken events + suggestion UI

**Files:**
- Modify: `assets/js/visual-mode.js` (`renderEvents`, plus new functions)

- [ ] **Step 1: Run resolver on broken events and render suggestions**

Update `renderEvents` so that for each broken event with a non-null fingerprint, the resolver runs and the result is rendered inside the event card. Find the section in `renderEvents` that handles broken events. Replace the `if (status.status === 'broken') { actions = … }` block with:

```javascript
var suggestionHtml = '';
if (status.status === 'broken') {
    var savedFp = null;
    if (evt.fingerprint) {
        try { savedFp = JSON.parse(evt.fingerprint); } catch (e) { savedFp = null; }
    }
    if (savedFp) {
        var resolution = resolveCandidates(savedFp);
        evt.__resolution = resolution;
        if (resolution.tier !== 'none' && resolution.candidates.length > 0) {
            suggestionHtml = renderSuggestionBlock(evt, resolution);
        }
    }

    actions = '<button class="epictr-btn epictr-btn-sm epictr-relink-manual" data-id="' + evt.id + '"><span class="dashicons dashicons-randomize"></span> Re-link manually</button>'
        + '<button class="epictr-btn epictr-btn-sm epictr-btn-danger epictr-delete-event" data-id="' + evt.id + '"><span class="dashicons dashicons-trash"></span> Delete</button>';
}
```

Append `suggestionHtml` to the event card HTML, just before the closing `</div>`:

```javascript
html += '<div class="epictr-event-item epictr-event-' + status.status + '" data-event-id="' + evt.id + '">'
    + '<div class="epictr-event-item-header">'
    + statusBadge
    + '<span class="epictr-event-item-name">' + escHtml(evt.reference_name) + '</span>'
    + '<span class="epictr-event-item-tag">' + escHtml(evt.event_tag) + '</span>'
    + '</div>'
    + '<div class="epictr-event-item-selector">' + escHtml(evt.selector) + '</div>'
    + suggestionHtml
    + '<div class="epictr-event-item-actions">' + actions + '</div>'
    + '</div>';
```

- [ ] **Step 2: Add the suggestion-renderer**

```javascript
function renderSuggestionBlock(evt, resolution) {
    var label = resolution.tier === 'high' ? 'Suggested re-link' : 'Possible match — please verify';
    var html = '<div class="epictr-relink-suggestion" data-event-id="' + evt.id + '">'
        + '<div><strong>' + label + '</strong></div>';

    resolution.candidates.forEach(function (c, idx) {
        var preview = (c.fp.text || c.fp.aria_label || c.fp.alt || '').slice(0, 60);
        var ctx = c.fp.section_heading ? ' (in “' + escHtml(c.fp.section_heading) + '”)' : '';
        var reasonsTooltip = c.reasons.join(', ');
        html += '<div class="epictr-suggestion-item" data-event-id="' + evt.id + '" data-candidate-idx="' + idx + '">'
            + '<span class="epictr-suggestion-preview" title="Match reasons: ' + escAttr(reasonsTooltip) + '">'
            + escHtml(preview || '(no visible text)') + ctx
            + '</span>'
            + '<div class="epictr-relink-suggestion-actions">'
            + '<button class="epictr-btn epictr-btn-sm epictr-suggestion-highlight" data-event-id="' + evt.id + '" data-candidate-idx="' + idx + '">Show</button>'
            + '<button class="epictr-btn epictr-btn-sm epictr-btn-primary epictr-suggestion-confirm" data-event-id="' + evt.id + '" data-candidate-idx="' + idx + '">Use this</button>'
            + '</div>'
            + '</div>';
    });

    html += '</div>';
    return html;
}
```

- [ ] **Step 3: Bind suggestion buttons after rendering**

At the end of `renderEvents`, after the existing `.epictr-relink-manual` binding, add:

```javascript
eventsContainer.querySelectorAll('.epictr-suggestion-highlight').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var eventId = parseInt(this.getAttribute('data-event-id'));
        var idx = parseInt(this.getAttribute('data-candidate-idx'));
        var evt = events.filter(function (e) { return e.id === eventId; })[0];
        if (evt && evt.__resolution) {
            highlightDomElement(evt.__resolution.candidates[idx].element);
        }
    });
});

eventsContainer.querySelectorAll('.epictr-suggestion-confirm').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var eventId = parseInt(this.getAttribute('data-event-id'));
        var idx = parseInt(this.getAttribute('data-candidate-idx'));
        var evt = events.filter(function (e) { return e.id === eventId; })[0];
        if (evt && evt.__resolution) {
            confirmRelink(eventId, evt.__resolution.candidates[idx], this);
        }
    });
});
```

- [ ] **Step 4: Add `highlightDomElement` and `confirmRelink`**

```javascript
function highlightDomElement(el) {
    if (!el) return;
    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    var prevOutline = el.style.outline;
    var prevOffset = el.style.outlineOffset;
    el.style.outline = '3px solid #f0b849';
    el.style.outlineOffset = '2px';
    setTimeout(function () {
        el.style.outline = prevOutline;
        el.style.outlineOffset = prevOffset;
    }, 2000);
}

function confirmRelink(eventId, candidate, btnEl) {
    var newSelector = generateSelector(candidate.element);
    var newFingerprint = candidate.fp;

    btnEl.classList.add('epictr-btn-loading');
    btnEl.disabled = true;

    var formData = new FormData();
    formData.append('action', 'epictr_relink_event');
    formData.append('nonce', config.nonce);
    formData.append('id', eventId);
    formData.append('selector', newSelector);
    formData.append('fingerprint', JSON.stringify(newFingerprint));

    fetch(config.ajaxUrl, { method: 'POST', body: formData })
        .then(function (r) { return r.json(); })
        .then(function (res) {
            if (res.success) {
                loadEvents();
            } else {
                btnEl.classList.remove('epictr-btn-loading');
                btnEl.disabled = false;
            }
        })
        .catch(function () {
            btnEl.classList.remove('epictr-btn-loading');
            btnEl.disabled = false;
        });
}
```

- [ ] **Step 5: Verify suggestion flow**

In a test site:
1. Save an event on a button with text "Buy now".
2. Edit the page so the button text changes to "Buy today" but the link href stays the same. Or simulate via DevTools: change the button's text and remove the class that the saved selector relies on.
3. Reload visual mode.

Expected:
- Event card shows red status with a "Possible match" or "Suggested re-link" panel underneath.
- "Show" highlights the candidate element on the page (yellow outline).
- "Use this" updates the event in the database — verify with `wp db query "SELECT id, selector FROM wp_epictr_events WHERE id=N"`.

- [ ] **Step 6: Commit**

```bash
git add assets/js/visual-mode.js
git commit -m "feat(visual-mode): wire resolver into broken events with suggestion UI"
```

---

## Task 12: Manual re-link flow

**Files:**
- Modify: `assets/js/visual-mode.js` (replace the stub from Task 8)

- [ ] **Step 1: Replace `startManualRelink` with the real flow**

Find the stub from Task 8 and replace with:

```javascript
var manualRelinkEventId = null;

function startManualRelink(eventId) {
    manualRelinkEventId = eventId;
    // Switch the "Select Element" mode into a "Re-link" mode by reusing startSelecting,
    // but the click handler will route to relinkOnClick instead of the new-event onClick.
    isSelecting = true;
    selectBtn.textContent = 'Cancel re-link';
    document.body.classList.add('epictr-selecting-active');
    document.addEventListener('mouseover', onMouseOver, true);
    document.addEventListener('click', relinkOnClick, true);
}

function stopManualRelink() {
    manualRelinkEventId = null;
    isSelecting = false;
    selectBtn.textContent = 'Select Element';
    document.body.classList.remove('epictr-selecting-active');
    highlightOverlay.style.display = 'none';
    document.removeEventListener('mouseover', onMouseOver, true);
    document.removeEventListener('click', relinkOnClick, true);
}

function relinkOnClick(e) {
    if (isSidebarElement(e.target)) return;
    e.preventDefault();
    e.stopPropagation();
    e.stopImmediatePropagation();

    var newSelector = generateSelector(e.target);
    var newFingerprint = captureFingerprint(e.target);
    var eventId = manualRelinkEventId;

    stopManualRelink();

    var formData = new FormData();
    formData.append('action', 'epictr_relink_event');
    formData.append('nonce', config.nonce);
    formData.append('id', eventId);
    formData.append('selector', newSelector);
    formData.append('fingerprint', JSON.stringify(newFingerprint));

    fetch(config.ajaxUrl, { method: 'POST', body: formData })
        .then(function (r) { return r.json(); })
        .then(function (res) {
            if (res.success) loadEvents();
        });

    return false;
}
```

- [ ] **Step 2: Verify**

In visual mode with an existing broken event that has no resolver suggestion (e.g. element entirely removed):
1. Click "Re-link manually".
2. The cursor enters select mode (highlight overlay follows mouse).
3. Click any element on the page.

Expected: the event re-renders as healthy, with the new selector. The event ID stays the same — verify with `wp db query "SELECT id, created_at, selector FROM wp_epictr_events WHERE id=N"`. The `created_at` should be unchanged.

Verify analytics history is preserved: `wp db query "SELECT COUNT(*) FROM wp_epictr_event_log WHERE event_id=N"` should match what it was before the re-link.

- [ ] **Step 3: Commit**

```bash
git add assets/js/visual-mode.js
git commit -m "feat(visual-mode): manual re-link flow preserves event id and history"
```

---

## Task 13: Backfill fingerprint on healthy events with no fingerprint

**Files:**
- Modify: `assets/js/visual-mode.js` (`renderEvents` body)

- [ ] **Step 1: Detect & backfill**

Inside the `events.forEach` in `renderEvents`, immediately after computing `status` and **before** the broken-handling branch, add:

```javascript
if (status.status === 'healthy' && !evt.fingerprint && status.element) {
    backfillFingerprint(evt.id, status.element);
}
```

- [ ] **Step 2: Add the AJAX caller**

```javascript
function backfillFingerprint(eventId, element) {
    var fp = captureFingerprint(element);
    if (!fp) return;

    var formData = new FormData();
    formData.append('action', 'epictr_backfill_fingerprint');
    formData.append('nonce', config.nonce);
    formData.append('id', eventId);
    formData.append('fingerprint', JSON.stringify(fp));

    // Fire-and-forget: this is a silent backfill, no user feedback needed.
    fetch(config.ajaxUrl, { method: 'POST', body: formData });
}
```

- [ ] **Step 3: Verify**

Pick an event that was created BEFORE this feature shipped (or manually `UPDATE wp_epictr_events SET fingerprint = NULL WHERE id = N`). Open visual mode on its page.

Expected: shortly after the page renders the events, a single network request to `admin-ajax.php?action=epictr_backfill_fingerprint` succeeds. Then:

```bash
wp db query "SELECT id, fingerprint IS NULL AS no_fp FROM wp_epictr_events WHERE id=N"
```

`no_fp` should now be `0`.

- [ ] **Step 4: Commit**

```bash
git add assets/js/visual-mode.js
git commit -m "feat(visual-mode): backfill fingerprint for healthy legacy events"
```

---

## Task 14: End-to-end smoke test

**Files:** none (verification only)

- [ ] **Step 1: Walk through the full lifecycle on a real test site**

1. Activate the plugin, navigate to a page with several buttons/links.
2. Save events on three different elements: an Elementor button, a Gutenberg `<a>` link, and a plain `<button>`. Verify each appears in the event list with green status.
3. Verify the database row for each event has a non-NULL `fingerprint` JSON.
4. Edit the page in Elementor: change the button's text label. Save the page. Reload visual mode.
5. Expected: the event for that button shows status broken with a "Suggested re-link" / "Possible match" panel pointing at the same button. Click "Use this". Status returns to healthy.
6. Edit the page in Elementor: delete one of the three tracked elements entirely. Reload visual mode.
7. Expected: that event shows status broken with no auto-suggestion (or only a "None" tier that doesn't render). Click "Re-link manually", select another element. Status returns to healthy with the new selector.
8. Verify `epictr_event_log` row counts for these events have not been disturbed by the re-link.
9. Manually `UPDATE wp_epictr_events SET fingerprint = NULL` for one event. Reload visual mode. Expected: the column is repopulated within seconds via the backfill endpoint.

Document any unexpected behavior as a follow-up issue rather than fixing inline.

- [ ] **Step 2: Verify frontend tracker is unchanged**

Open the test page as a logged-out visitor (Incognito). Confirm:
- `epictrConfig` is present on `window` (or in JS scope).
- `epictr_track_visit` AJAX fires on page load.
- Clicking a tracked element fires `epictr_track_event`.
- `epictr_event_log` rows are added.

No new requests for fingerprints from the frontend. The tracker.js file should be unmodified.

- [ ] **Step 3: Commit any test-site notes**

If the smoke test reveals minor issues (e.g. a typo in a label), fix and commit. Otherwise:

```bash
git tag -a "fingerprint-relink-smoke-passed-$(date +%Y%m%d)" -m "Manual smoke test passed"
```

---

## Spec coverage

| Spec section | Implementing task(s) |
|---|---|
| Goals 1–5 | Tasks 1–13 (all goals covered) |
| Fingerprint structure | Tasks 4, 5, 6 |
| Tier-A signals | Task 6 (capture), Task 10 (compare) |
| Tier-B signals | Task 6, Task 10 |
| Generated-pattern filter | Task 4 |
| Section heading extraction | Task 5 |
| Resolver step 1–5 (candidate gen, hard filter, tier classification, ambiguity, margin) | Task 10, Task 11 |
| Visual editor UX (status, banner, confirm, manual re-link) | Tasks 8, 9, 11, 12 |
| Frontend tracker unchanged | Verified in Task 14 |
| Database migration (`fingerprint` column) | Task 1 |
| Backfill of existing events | Task 13 |
| Edge cases (icon-only, repeated CTAs, page rebuilt, multilingual) | Task 14 smoke test exercises these where possible |

**Out of scope (deferred from spec):**
- Admin-bar counter for non-healthy events on the current page. The spec mentioned this as a proactive admin signal; it requires either a server-side DOM check (not feasible) or a per-user/per-page transient that visual-mode populates. Defer to a follow-up plan once the core re-linking flow has shipped and we have data on whether the in-sidebar banner is sufficient.
- Detecting and surfacing "selector matches multiple elements" as ambiguous (Task 8 step 1 explicitly punts this — currently treated as healthy).
- Cleanup of orphaned events (events whose page no longer exists).

These are listed in the spec's "Out of scope" section already; the deferrals above are confirming the same.
