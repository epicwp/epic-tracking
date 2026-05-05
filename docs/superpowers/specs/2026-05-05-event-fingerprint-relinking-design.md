# Event Fingerprint & Re-linking — Design

**Date:** 2026-05-05
**Status:** Approved (brainstorming) — pending implementation plan
**Plugin:** epic-tracking

## Problem

Events are stored as a single CSS selector per element. When a page is edited (theme/template rewrite, Elementor widget edit, button text change), the saved selector no longer matches the intended element. Tracking silently breaks: the visual editor shows no events on the page, the frontend tracker binds nothing, and analytics records no triggers. The admin has no signal that anything is broken until they notice missing data.

## Goals

1. Survive the common editing scenarios — theme/template changes (scenario C) and text/Elementor edits (scenario D) — automatically where the intended element can be unambiguously identified.
2. When automatic identification is uncertain, surface a clear admin signal with a 1-click confirm flow (no silent guessing).
3. When automatic identification fails entirely, allow the admin to re-link an *existing* event to a new element rather than recreating it (preserving the event ID and historical analytics).
4. Backfill protection for currently-healthy events without admin action.
5. Zero impact on frontend tracker complexity or determinism.

## Non-goals

- Self-healing on the public frontend. The tracker stays selector-only for predictability and to avoid silently mis-attributing analytics events.
- Page-level "did anything change?" detection (timestamps and dynamic content make this too noisy).
- Recovering events whose source element was deleted entirely; those still require manual re-link.
- Modifying post content (no injecting marker classes into Elementor/Gutenberg data).

## High-level approach

At event-save time, capture a **fingerprint** of the chosen element alongside its CSS selector. The fingerprint isolates *content-level identity* (text, link target, accessibility labels, section context, widget type) from *structural position* (DOM path, sibling index). When the saved selector returns zero matches in the visual editor, a resolver scores candidate elements on the page against the saved fingerprint and proposes re-links at three confidence levels.

The frontend tracker remains exact-selector-only.

## Fingerprint structure

Stored as JSON in a new `fingerprint` column on `epictr_events`. All values are pre-normalized at capture time so resolver-side comparison is fast and deterministic.

```json
{
  "tag": "a",
  "text": "Order today",
  "text_normalized": "order today",
  "href_path": "/shop/checkout",
  "aria_label": "Order today",
  "role": null,
  "alt": null,
  "img_src_basename": null,
  "form_name": null,
  "form_type": null,
  "widget_type": "button.default",
  "block_name": null,
  "stable_classes": ["elementor-button", "elementor-size-md"],
  "stable_data_attrs": { "data-widget_type": "button.default" },
  "section_heading": "Pricing",
  "section_heading_normalized": "pricing",
  "section_heading_level": 2,
  "position_in_section": 0
}
```

### Tier A — strong, semantic signals

A single Tier-A exact match is sufficient for high-confidence re-link.

| Field | Source | Why stable |
|---|---|---|
| `text_normalized` | `el.textContent`, lowercased, whitespace-collapsed, surrounding punctuation stripped | Visible label rarely changes without intent |
| `href_path` | `URL(el.href).pathname + URL(el.href).search` (host stripped) | Link target survives template rewrites and dev/staging host swaps |
| `aria_label` | `el.getAttribute('aria-label')` | Explicit a11y label, dev-chosen |
| `alt` | `el.getAttribute('alt')` (img only) | Image identity description |
| `img_src_basename` | filename portion of `src`, query-stripped | Survives CDN/host changes |
| `form_name` + `form_type` | `name` + `type` for inputs/selects | Form-field semantics never change without intent |
| `widget_type` | `el.closest('[data-widget_type]').getAttribute('data-widget_type')` | Elementor widget-instance type tag |
| `block_name` | `el.closest('[data-block]').getAttribute('data-block')` | Gutenberg block-type tag |

### Tier B — context signals (tiebreakers and confirmers)

Never decisive alone; combine with Tier A or accumulate.

| Field | Source |
|---|---|
| `tag` | `el.tagName.toLowerCase()` — must match or be in compatible-tag set |
| `role` | `el.getAttribute('role')` |
| `stable_classes` | `el.classList` filtered through generated-pattern detector (see below) |
| `stable_data_attrs` | `data-*` attributes whose values pass the generated-pattern filter |
| `section_heading_normalized` | text of the nearest preceding `<h1>`–`<h6>` (see "Section heading extraction" below) |
| `position_in_section` | index of element among same-tag siblings within its section |

### Excluded (Tier C)

Deliberately not captured. Including them would re-introduce the brittleness this design is meant to fix.

- DOM path / `nth-of-type` chains
- Auto-generated IDs and classes (filter described below)
- Inline styles and computed CSS
- Pixel position / bounding box (responsive-dependent)
- Plugin-builder instance IDs (`elementor-element-{hash}`, `wp-block-{type}-{hash}`, `et_pb_{hash}`)

## Generated-pattern filter

A class or attribute value is considered "generated" (and excluded from `stable_classes` / `stable_data_attrs`) if it matches **any** of:

1. Contains a hex run of 6+ characters: `/[a-f0-9]{6,}/`
2. Ends with an underscore-or-dash followed by 3+ digits: `/[_-]\d{3,}$/`
3. Matches a UUID pattern: `/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}/`
4. Matches one of the known noise patterns:
   - `elementor-element-{anything}`
   - `elementor-repeater-item-{anything}`
   - `wp-block-{type}-{hash}` where the hash trips rule 1
   - `et_pb_{module}_{number}`

Critically, **prefix-only matches do not exclude**. `elementor-button`, `elementor-widget-heading`, `wp-block-button`, `et_pb_section` all stay — they are widget-type indicators and stable across edits within the same builder.

## Section heading extraction

Walk up from the element to find a "section root" — the first ancestor matching:
- `<section>`, `<article>`, `<aside>`, `<header>`, `<footer>`, `<main>`, `<nav>`, or
- `[role="region"]`, `[role="article"]`, `[role="navigation"]`, or
- An Elementor section: `[data-element_type="section"]`

Within that section root, the section heading is the **first** `<h1>`–`<h6>` in document order.

If no section root exists, the section heading is the **nearest preceding** `<h1>`–`<h6>` in document order across the entire document. If no heading exists, `section_heading` is `null` (and the resolver weights this as missing rather than "empty").

## Resolver — matching algorithm

Runs only in the admin visual editor (not in the frontend tracker). Triggered when an event's saved selector returns zero matches on the current page.

### Step 1 — candidate generation

Build candidate set: all elements on the page with a tag in the **compatible-tag set** of the saved fingerprint's tag.

| Saved tag | Compatible candidates |
|---|---|
| `a` | `a`, `button`, `[role="link"]`, `[role="button"]` |
| `button` | `button`, `a`, `input[type=submit]`, `input[type=button]`, `[role="button"]` |
| `input` | `input`, `textarea`, `select` |
| `img` | `img`, `picture > img` |
| anything else | exact tag match only |

### Step 2 — hard filter

Each candidate must satisfy at least one of:
- One Tier-A exact match (text, href_path, aria_label, alt, img_src_basename, widget_type, block_name, or form_name+form_type pair), OR
- Tag match plus two or more Tier-B signal matches.

Candidates failing both are discarded.

### Step 3 — confidence tiering

Each surviving candidate is classified into one of three tiers. Only the **highest-tier** candidates are surfaced in the UI.

**High** — auto-suggested with prominent 1-click confirm:
- `href_path` exact + `tag` exact + `section_heading` exact, OR
- `aria_label` exact + `tag` exact, OR
- `text` exact + `tag` exact AND no other element on the page has the same `text` + `tag`, OR
- `img_src_basename` exact + `alt` exact, OR
- `widget_type` exact + `text` exact, OR
- `widget_type` exact + `href_path` exact

**Medium** — surfaced as candidate, requires admin verification before applying:
- `text_normalized` Dice coefficient ≥ 0.75 + `section_heading` exact + `tag` match, OR
- `href_path` exact + `tag` match (no section confirmation), OR
- `widget_type` exact + `tag` match (no text/href confirmation), OR
- ≥ 3 Tier-B signal matches plus tag match

**None** — not surfaced; event marked "broken — manual re-link required":
- Tag match alone, or only Tier-B without enough overlap

### Step 4 — ambiguity handling

If two or more candidates land in the same tier (especially common for repeated CTAs like multiple "Read more" links), all are surfaced side-by-side with their distinguishing context — typically section heading and a small visual preview (highlight on hover).

The admin picks one explicitly. There is no "best of two High candidates" auto-pick.

### Step 5 — margin requirement

Within a tier, the top candidate must beat the second-best candidate by a minimum signal-count margin (one additional Tier-A or two additional Tier-B matches). Otherwise the candidates are surfaced as ambiguous (Step 4) regardless of tier.

## Visual editor UX

### Page state on load

When visual mode loads on a page with configured events, for each event:
1. Run `document.querySelectorAll(event.selector)`.
2. If exactly one match → status = ✓ healthy.
3. If 0 matches → run resolver against the saved fingerprint.
4. If 2+ matches → status = ✓ healthy (frontend tracker also binds to all matches via the existing `data-epictr-id` mechanism). The case where multiple matches is the *wrong* outcome (e.g. a duplicated widget) is out of scope for this design; could be detected and surfaced as an "ambiguous selector" warning in a follow-up.

Each event card in the sidebar shows status:
- ✓ healthy
- 🔄 suggested re-link (High tier) — green border, "Confirm re-link" button + "Reject" button
- ⚠ candidates found (Medium tier) — amber border, expand to show 1–N candidates with "Use this" per candidate
- ❌ broken (None tier or no fingerprint) — red border, "Re-link manually" button

### Banner

If any event on the page is in 🔄/⚠/❌ state, show a top-of-sidebar banner: *"N events on this page need attention."*

### Confirm/reject re-link

- **Confirm (High or Medium)**: update the event's `selector` and `fingerprint` to the candidate's values. Database round-trip. UI re-renders event card to ✓ healthy.
- **Reject**: clears the suggestion for this session and falls back to manual re-link UI for that event.

### Manual re-link

A "Re-link manually" button on a broken event enters element-select mode (same flow as creating a new event). When the admin clicks an element, the existing event is updated in place — same `id`, `event_tag`, `reference_name`, `created_at` — only `selector` and `fingerprint` change. Historical entries in `epictr_event_log` remain associated with the same event ID, so analytics history is preserved.

### Admin-bar signal (out of visual mode)

While browsing the frontend with the admin bar visible, the "Edit Tracking" node carries a counter or icon if the current page has any non-healthy events. This is what gives the admin proactive awareness without having to open visual mode on every page. Counter is computed by an AJAX call on admin-bar render; cached briefly per request.

## Frontend tracker

**Unchanged.** Still reads `events` (each with `selector`) from `epictrConfig` and binds via `document.querySelector(selector)`. No fingerprint logic on the frontend. Rationale: avoid silent mis-attribution in analytics, keep tracker.js minimal, keep page-load cost negligible.

This means: until an admin visits the visual editor on a page (or visits the page with the admin bar visible) and confirms the resolver's suggestion, the broken event remains unbound on the frontend. That is the intended trade-off — admin bevestiging > silent self-heal.

## Database migration

Add one column:

```sql
ALTER TABLE {prefix}epictr_events ADD COLUMN fingerprint LONGTEXT NULL;
```

Bumped `Database::DB_VERSION` triggers `maybeUpgrade()` (which now runs on every request, per the 1.3.8 fix), which calls `dbDelta()` to add the column. Existing rows get `NULL`.

## Backfill of existing events

When visual mode loads on a page, for each event whose saved selector successfully resolves to a unique element:
- If `fingerprint IS NULL`, capture a fingerprint from the matched element and persist it.

This happens silently in the background, no admin action required. After the first admin visit to each page, every healthy event on that page is fingerprint-protected for the future.

For events whose selector is **already broken** when this feature ships: there is nothing to backfill against, so no fingerprint can be captured automatically. These events stay in the ❌ broken state until the admin manually re-links once. After that single manual action, a fresh fingerprint is captured and they're protected from then on.

## Edge cases

| Case | Behavior |
|---|---|
| Element with no text, href, aria-label, or alt (e.g., decorative icon button) | Fingerprint relies on `widget_type` / `block_name` / `stable_classes` + section heading + tag. Tier B accumulation can still hit Medium. Otherwise → manual re-link. |
| Three identical "Read more" links in different sections | Resolver finds three High-tier candidates differentiated only by section heading. Step 4 triggers — all three surfaced with section context for admin to choose. |
| Page entirely rebuilt, no overlap with old fingerprint | Resolver finds zero candidates passing the hard filter → ❌ broken → manual re-link. |
| Page deleted | `getEventsForPage` simply returns events for a URL that no longer exists. Visual mode never loads there. Future cleanup tooling could surface "orphaned events" in the admin dashboard, out of scope here. |
| Element duplicated; both old and new exist | Resolver may find the element via the original selector (still healthy). The duplicate is ignored. No action. |
| Saved selector matches multiple elements after a duplication | Currently treated as healthy (binds to the first). Future improvement could detect this and prompt for disambiguation; out of scope here. |
| Multilingual sites (text differs per language) | The event's `page_url` is path-specific, so events are scoped per language URL. Each language's events fingerprint against their own translated text. No special handling needed. |

## Out of scope (not in this design)

- Confidence tuning telemetry (no learning loop; thresholds are fixed)
- A/B-tested threshold values
- Cross-page event templates ("apply this event to all pages with selector X")
- Bulk re-link workflow across multiple broken events on different pages
- An exposed Database column for fingerprint inspection in admin tables
- Frontend self-healing tracker

These can be considered in future iterations once the core re-linking flow is in production and we have data on which cases admins encounter most.

## Risks and trade-offs

- **Fingerprint capture cost in JS**: For typical pages (< 1000 elements), capture is sub-millisecond. Acceptable.
- **Resolver cost in JS**: For pages with many candidates and many broken events, worst case is O(events × candidates). On a 200-element page with 10 broken events, ~2000 candidate-evaluations, each comparing a small JSON object — well under a second. Acceptable for admin-only path.
- **JSON storage size**: Fingerprints are typically 200–500 bytes. For the largest sites with thousands of events this is negligible vs. event_log row volumes.
- **Wrong auto-suggest accepted by admin**: If the resolver surfaces a wrong element at High tier and the admin confirms without checking, the event silently rebinds wrong. Mitigation: the visual editor highlights the candidate element on hover/click in the page, so the admin sees what they're confirming. Also: High-tier requires multiple co-confirming signals.
- **Stable-class filter false positives**: A class that happens to contain 6 hex chars but is actually stable (`elementor-button-link-cta-3a4b5c`?) would be excluded. Acceptable — it just means one less Tier-B signal; resolution still works on Tier-A.

## Implementation surface

Files expected to change:
- `src/Database.php` — schema migration, `fingerprint` column, getters/setters that include fingerprint
- `src/VisualMode.php` — AJAX endpoints for `epictr_relink_event` and `epictr_backfill_fingerprint`
- `assets/js/visual-mode.js` — fingerprint capture, resolver, status UI, manual re-link flow
- `assets/css/visual-mode.css` — status badges and banner styling
- New helper module (JS): fingerprinting + resolver pure functions, isolated for testability
- `src/Admin.php` or new — admin-bar counter for non-healthy events on current page

No changes to:
- `assets/js/tracker.js`
- `src/Tracker.php` (frontend AJAX endpoints unchanged)
