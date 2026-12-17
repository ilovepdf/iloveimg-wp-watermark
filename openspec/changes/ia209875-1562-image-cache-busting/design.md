# Design: Show the current image right after a watermark or Restore

Jira: IA209875-1562

## Technical Approach

The plugin overwrites attachment files at the same URL, and the server sends no `Cache-Control`, so
browsers reuse a heuristically cached copy. The fix makes each image URL that wp-admin renders change
whenever its file changes. It also updates the row thumbnail in place after an AJAX watermark.

1. **Server: versioned URLs at render time.** `Ilove_Img_Wm_Plugin::admin_init()` registers three
   core filters: `wp_get_attachment_image_src`, `wp_calculate_image_srcset` and
   `wp_prepare_attachment_for_js`. Each one passes image URLs through a single helper,
   `Ilove_Img_Wm_Resources::add_version_to_url()`. The helper maps the URL to its file in the
   uploads dir and appends `iloveimg_v=<filemtime>` with `add_query_arg()`. When the file is missing
   or the URL is outside uploads, the URL stays unchanged. `admin_init` only runs in wp-admin,
   admin-ajax and admin-post, so the front end is untouched. Everything rendered from these functions
   inherits the version: list thumbnails (core and plugin), srcset, the attachment edit screen, the
   grid/modal payload, and the plugin's per-size detail links (`wp_get_attachment_image_url`). That
   includes AJAX fragments, because they are rendered at request time.
2. **Server: one URL→path normalization.** The URL→path mapping moves into
   `Ilove_Img_Wm_Resources::get_upload_path_from_url()`. It ignores the scheme, query string,
   fragment and percent-encoding, which is the logic currently in step 2 of `resolve_overlay_path()`.
   `Process::resolve_source_path()` delegates to it. This fixes the real bug that the versioned
   `src` would otherwise cause at `Process.php:195`: `file_exists` fails, every size is silently
   skipped, and status 2 is still written. It also removes the duplicated step 2 from
   `resolve_overlay_path()`. The proposal's constraint saying that `resolve_source_path()` "already
   strips query strings" is wrong; see the correction in `exploration.md`.
3. **Server: complete done fragment.** The two AJAX "done" branches (`Plugin.php:207-209` and
   `:327-330`) call one new `render_watermark_done_fragment()`. It renders the details, the
   **Restore button** (same `render_button_restore()` as `get_status_of_column()` status 2), the
   overview counts, and a new hidden `<span class="iloveimg-wm-image-urls">`. The span carries a JSON
   map from each size's unversioned URL to its versioned URL, following the
   `render_overview_counts()` hidden-span pattern.
4. **Client: one refresh point.** `applyFragment()` in `dev/js/common/rowStatus.js` is the single
   function that every watermark path already uses to swap the status cell: single click, both
   poll fallbacks, the page-load poller, bulk, and Watermark all. After the swap it reads the span, if
   present. It then rewrites `src` and every `srcset` candidate of the `<img>` elements in the same
   `<tr>` whose unversioned URL is in the map. Failure and poll fragments carry no span, so the
   thumbnail stays as it was.
5. **Restore.** Restore and Restore all keep `location.reload()`, and the reloaded page renders new
   versioned URLs. The restore button switches to delegated binding, so the buttons that now arrive in
   done fragments work without a reload.

## Architecture Decisions

### Decision: Version value and parameter name

**Choice**: `filemtime()` of the specific size file, read after `clearstatcache( true, $path )`,
appended as the query arg `iloveimg_v` with `add_query_arg()`. A missing or unreadable file means no
parameter. The value is always `(string) (int)`.
**Alternatives considered**: (a) monotonic post meta, rejected in the proposal because it needs writes
on every path and misses partial failures. (b) The bare `v` key used in the proposal wording.
(c) A hash of the file, which reads the whole file on every render.
**Rationale**: The user confirmed mtime on 2026-12-16. Every writer (SDK `download()`, `copy()` in
`rcopy()`, core regeneration) updates it, so partial failures are covered too. The prefixed key
follows the plugin's `iloveimg_*` naming. It also satisfies the spec scenario "existing query
arguments are preserved": `add_query_arg('v', …)` would *replace* a third-party `v` (CDN variant,
another cache buster), while `iloveimg_v` can only replace itself, so applying it twice is safe.
`clearstatcache` is required because the watermark request stats each file through the filter at
`Process.php:184`, then overwrites it at `:212` and renders the fragment in the same request.
**Reversible**: Yes. Rename the constant, or revert. No data is written.

**Amendment (2026-12-16, after the first probe run)**: the probe showed `FAIL unchanged` on `full`
after RESTORE. The restore wrote the original bytes within the same second as the previous
watermark download, so `filemtime()` alone did not change. The version is now
`<filemtime>-<filesize>`, both read from the same `stat` after `clearstatcache( true, $path )`. It
still needs no extra I/O. A collision now requires the same second **and** the same byte size,
which is practically impossible for a watermarked file and its original. A content hash was rejected
because it reads the whole file on every render. The user approved this on 2026-12-16.

### Decision: Where the version helpers live

**Choice**: Static methods plus a constant on the existing `Ilove_Img_Wm_Resources`:
`IMAGE_VERSION_ARG`, `get_upload_path_from_url()`, `get_file_version()`, `add_version_to_url()`,
`render_image_urls()` and `render_watermark_done_fragment()`. The filter callbacks and their
registration live on `Ilove_Img_Wm_Plugin`, like every other hook callback there (for example
`column_id_row` → `Resources::get_status_of_column`).
**Alternatives considered**: A new `Ilove_Img_Wm_Image_Version` class. Keeping the helper private in
`Ilove_Img_Wm_Process`.
**Rationale**: `Resources` is the plugin's static helper bag and is already used by both `Plugin` and
`Process`. A new class for about 40 lines is not justified (YAGNI). `Process` is the wrong home: its
constructor carries API keys, and the filters must not instantiate it.
**Reversible**: Yes.

### Decision: How a URL maps to its file (all three filters)

**Choice**: Map by URL, not by attachment ID or size name. `get_upload_path_from_url( $url )`:
- strips the scheme on both sides and drops `?query` and `#fragment`;
- applies `rawurldecode`;
- requires the URL to start with `trailingslashit( uploads baseurl )`;
- rejects any `..` path segment;
- returns `basedir . relative`, or `''`.

The callbacks then:
- `wp_get_attachment_image_src` (`$image` may be `false`): version `$image[0]` when it is a non-empty
  string.
- `wp_calculate_image_srcset`: version each `$sources[*]['url']`. Because the mapping uses the URL,
  `$attachment_id` (which can be `0`) and `$image_meta` are not needed. Matching ignores the scheme,
  so it also covers core's `is_ssl()` https rewrite of `$image_baseurl` (`media.php:1508-1521`).
- `wp_prepare_attachment_for_js`: version only `$response['sizes'][*]['url']`. The top-level
  `$response['url']` stays unversioned on purpose: it is the "File URL" copy field, and it is what the
  settings watermark-image picker saves (`dev/js/watermark/preview.js:267`).

**Alternatives considered**: (a) Resolve through the attachment's metadata
(`dirname( get_attached_file() )` + basename). This needs an ID, which srcset may not provide, and
risks false positives for `$icon` URLs that share a basename. (b) A separate helper for filters,
leaving `resolve_source_path()` as is, which would be the third URL→path helper flagged in the
exploration. (c) Filtering `wp_get_attachment_url`, which `image_downsize()` drops for intermediate
sizes and which would also pollute "File URL" and saved option values.
**Rationale**: The URL is the one input every filter has. Mapping it is size-accurate by
construction, so `-scaled` originals resolve to the `-scaled` file because that is the URL core
emits. Mime-type icons (`$icon = true`) live outside uploads and resolve to `''`, so they are left
alone. It is also exactly the normalization that `resolve_source_path()` needs for the `?iloveimg_v=`
src at `Process.php:195`, so one helper serves both and `resolve_overlay_path()` step 2 becomes
redundant and is removed. Its step 1 now does the same work. URLs rewritten to a CDN host get no
version (no breakage, just no cache-busting). This is an accepted limitation.
**Reversible**: Yes.

### Decision: Thumbnail data in the done fragment, and what the JS rewrites

**Choice**: `render_image_urls( $id )` echoes
`<span class="iloveimg-wm-image-urls" hidden data-iloveimg-wm-image-urls="{json}"></span>`.
The JSON is `{ "<url without ?#>": "<versioned url>" }` for `full` plus every
`wp_get_attachment_metadata()['sizes']` key. Each value comes from `wp_get_attachment_image_src()`
passed through `add_version_to_url()`, which is idempotent and does not depend on the hooks being
registered. The JSON is encoded with `esc_attr( wp_json_encode() )`. In JS, `applyFragment()` calls a
module-private `refreshRowImages( $td, html )` after `$td.html( html )`, which:
- parses the span with `jQuery('<div>').html(html).find(...)` (the same pattern as
  `applyOverviewCounts`);
- runs `JSON.parse` inside try/catch, logging `console.error` on bad data and returning, so a failure
  is never silent;
- for each `$td.closest('tr').find('img')`, rewrites `src` and each `srcset` candidate (split on
  `/,\s+/`, the separator core emits) whose `url.split(/[?#]/)[0]` is a key of the map. `sizes` is
  not touched.

**Alternatives considered**: (a) Send one thumbnail URL and set only `src`. This fails because the
browser picks from `srcset`, and the size used differs between screens (`thumbnail` in the plugin
table, `[60,60]` in the core list). (b) Remove `srcset`, which is simpler but changes the row markup
and HiDPI behaviour. (c) Look up the thumbnail with screen-specific selectors (`td.file img`,
`td.column-title .media-icon img`), which is brittle and duplicated.
**Rationale**: Matching by URL is screen-agnostic. It covers both list tables, any size, and srcset.
Only images that belong to this attachment change, so the spinner and other plugin assets are left
alone. The span is emitted only in done fragments, so failure and poll fragments leave the thumbnail
unchanged, as the "Watermark fails" scenario requires. Rows without an image (the `post.php` meta-box
table) are a no-op, as the "Row without a thumbnail" scenario requires. The span class must never
contain the substrings `iloveimg_watermarking` or `iloveimg_sizes_watermarked`, because
`hasPollDiv()` and `isDoneFragment()` are substring checks.
**Reversible**: Yes.

### Decision: Refresh from inside `applyFragment()` rather than from each done branch

**Choice**: Call `refreshRowImages()` inside `applyFragment()` in `dev/js/common/rowStatus.js`.
`dev/js/watermark/index.js` and `dev/js/bulk/index.js` are not modified.
**Alternatives considered**: Add an explicit call next to each of the 6 `applyOverviewCounts()` call
sites (`watermark/index.js` :66, :92, :122, :209, :335 and `bulk/index.js` :99), mirroring how counts
are applied.
**Rationale**: The risk register flags "a path misses the refresh" as Medium, and there are 6 call
sites across two duplicated bulk UIs. Every swap already goes through `applyFragment()`. The refresh
only acts when the done-only span is present, so placing it there covers current and future paths and
cannot misfire on non-done fragments. This deviates from the per-branch pattern of
`applyOverviewCounts()`, and the trade-off is deliberate. A sibling change in `iloveimg-wp-compress`
should mirror the same placement to keep the two `rowStatus.js` files parallel.
**Reversible**: Yes.

### Decision: Restore button in done fragments, and a single done-fragment renderer

**Choice**: Add `Ilove_Img_Wm_Resources::render_watermark_done_fragment( int $image_id ): void`,
which renders the following, in order:
- `render_watermark_details()`;
- `render_button_restore()`;
- `render_overview_counts()`;
- `render_image_urls()`.

Both AJAX done branches in `Ilove_Img_Wm_Plugin` (`ilove_img_wm_library` and
`ilove_img_wm_library_is_watermarked` status 2) call it instead of their current two calls.
`render_watermark_details()` itself is unchanged; `get_status_of_column()`, `show_media_info()` and
the list table still call it directly. Update the `render_overview_counts()` docblock to say it is
called through this method.
**Alternatives considered**: (a) Swap the done branches to `get_status_of_column( $id, false )`.
When 0 sizes were marked watermarked, that falls into the "Watermark button" branch, which breaks
`isDoneFragment()`, and it would not carry the counts or URLs. (b) Add `render_button_restore()`
inside `render_watermark_details()`, which would duplicate the button in `get_status_of_column()` and
`show_media_info()`.
**Rationale**: The page-load equivalent of a done row (`get_status_of_column` status 2, and
`show_media_info`) is details plus restore. The fragment now matches it. The two branches already
duplicate two calls and would otherwise duplicate four. Diverging branches are exactly what would
leave the poller path without a Restore button, so extracting the renderer is justified by a real
duplication in two places. `render_button_restore()` keeps its own gates (backup on and the ID in
`iloveimg_images_to_restore`) and its nonce (`Ilove_Img_Wm_Plugin::get_img_nonce()`, created in
`admin_init`, which fires in admin-ajax). No auth changes.
**Reversible**: Yes.

### Decision: Delegated restore binding

**Choice**: In `dev/js/common/backup/restoreFile.js`, replace the direct `.on('click')` with
`jQuery( document ).on( 'click', '.iloveimg-watermark.iloveimg_restore_button_wrapper .iloveimg_restore_button', handler )`.
The handler body is unchanged; it already uses `event.currentTarget`, which jQuery sets to the matched
button under delegation. `initRestoreFile()` is still called once from `main.js:74`.
**Alternatives considered**: Re-bind after each `applyFragment()`, which is the kind of re-binding the
proposal moves away from. Use the selector `button.iloveimg-watermark`, which does not work because
the restore `<button>` does not carry that class; only its wrapper does.
**Rationale**: This matches the watermark button's delegated binding (`main.js:16,30,46`). The
wrapper-qualified selector does not catch the compress plugin's restore buttons. The watermark
handler's `button.iloveimg-watermark` selector does not match the restore button, so a click never
fires both handlers. The nonce is still read from the sibling hidden input, and the server checks in
`ilove_img_restore()` are unchanged.
**Reversible**: Yes.

### Decision: Hook registration seam

**Choice**: Add a public method `Ilove_Img_Wm_Plugin::register_image_version_filters(): void`, which
adds the three filters (priority 10, 1 accepted arg each). `admin_init()` calls it.
**Alternatives considered**: Inline `add_filter` calls in `admin_init()`.
**Rationale**: The manual WP-CLI probe must exercise the real filters. `admin_init` never fires under
WP-CLI, and calling the whole `admin_init()` would also register `process_attachment`, which could
auto-watermark during Restore's regeneration. One small method with two real callers is the minimum.
**Reversible**: Yes.

## Data Flow

### Render-time versioning (any wp-admin page or admin-ajax response)

    wp_get_attachment_image() / wp_get_attachment_image_url() / wp_prepare_attachment_for_js()
            │
            ├─ wp_get_attachment_image_src ──→ Plugin::version_attachment_image_src  ─┐
            ├─ wp_calculate_image_srcset   ──→ Plugin::version_image_srcset           ├─→ Resources::add_version_to_url($url)
            └─ wp_prepare_attachment_for_js──→ Plugin::version_attachment_for_js      ─┘          │
                                                                                                   ▼
                                     get_upload_path_from_url($url) ──→ get_file_version($path)
                                     (scheme/query-insensitive,         clearstatcache(true,$path)
                                      inside uploads, no "..")          is_file ? (string) filemtime : ''
                                                                                   │
                                     '' → URL unchanged    else → add_query_arg('iloveimg_v', mtime, $url)

### Watermark → in-place thumbnail refresh (single, poller, bulk, watermark-all)

    Browser (rowStatus.js)              admin-ajax (admin_init ran → filters on)        Disk
      │ POST ilove_img_wm_library / _is_watermarked
      │──────────────────────────────────▶│
      │                                   │ Process::watermark()
      │                                   │   wp_get_attachment_image_src → "...jpg?iloveimg_v=T0"
      │                                   │   resolve_source_path → get_upload_path_from_url (strips ?)
      │                                   │   SDK download() ────────────────────────────▶ overwrite (mtime T1)
      │                                   │ render_watermark_done_fragment($id)
      │                                   │   details (links ?iloveimg_v=T1, stat cache cleared)
      │                                   │   restore button (gated: backup on + id in restore list)
      │                                   │   counts span
      │                                   │   <span class="iloveimg-wm-image-urls" data-…='{base: base?iloveimg_v=T1}'>
      │◀──────────── done fragment ───────│
      │ applyFragment($td, html)
      │   $td.html(html)                      (Restore button now live via delegated binding)
      │   refreshRowImages($td, html)
      │     $td.closest('tr').find('img') → rewrite src + srcset candidates found in the map
      │ GET ...-150x150.jpg?iloveimg_v=T1   (new URL → cache miss → watermarked bytes)
      │ applyOverviewCounts(html) (unchanged, per branch)

A failure or poll fragment has no `iloveimg-wm-image-urls` span, so `refreshRowImages` returns
straight away and the thumbnail is not touched.

### Restore → reload

    Browser                                   admin-ajax                                Disk
      │ click .iloveimg-watermark.iloveimg_restore_button_wrapper .iloveimg_restore_button
      │ (delegated on document; also works for rows swapped in by AJAX)
      │ POST ilove_img_wm_restore {_wpnonce, id} ─▶ nonce check (unchanged)
      │                                           rcopy(backup → attached file) ─────▶ mtime T2
      │                                           regenerate_attachment_data ────────▶ sizes rewritten (mtime T2)
      │◀────────────── {success} ─────────────────│
      │ location.reload()
      │ GET upload.php ───────────────────────────▶ list renders src/srcset ?iloveimg_v=T2
      │ GET ...jpg?iloveimg_v=T2 (new URL → original bytes on first load)

Restore all follows the same flow: `ilove_img_wm_restore_all`, then `location.reload()`, then the
page renders `?iloveimg_v=T2`.

## Contracts

| Name | Kind | Declared in | Consumed by |
|------|------|-------------|-------------|
| `Ilove_Img_Wm_Resources::IMAGE_VERSION_ARG` (`'iloveimg_v'`) | const | `admin/Ilove_Img_Wm_Resources.php` | `admin/Ilove_Img_Wm_Resources.php`, `tests/manual/verify-image-refresh.php` |
| `Ilove_Img_Wm_Resources::get_upload_path_from_url( string $url ): string` | func | `admin/Ilove_Img_Wm_Resources.php` | `admin/Ilove_Img_Wm_Process.php` (`resolve_source_path`), `admin/Ilove_Img_Wm_Resources.php` |
| `Ilove_Img_Wm_Resources::get_file_version( string $path ): string` | func | `admin/Ilove_Img_Wm_Resources.php` | `admin/Ilove_Img_Wm_Resources.php` |
| `Ilove_Img_Wm_Resources::add_version_to_url( string $url ): string` | func | `admin/Ilove_Img_Wm_Resources.php` | `admin/Ilove_Img_Wm_Plugin.php`, `admin/Ilove_Img_Wm_Resources.php` |
| `Ilove_Img_Wm_Resources::render_image_urls( int $image_id ): void` | func | `admin/Ilove_Img_Wm_Resources.php` | `admin/Ilove_Img_Wm_Resources.php` |
| `Ilove_Img_Wm_Resources::render_watermark_done_fragment( int $image_id ): void` | func | `admin/Ilove_Img_Wm_Resources.php` | `admin/Ilove_Img_Wm_Plugin.php`, `tests/manual/verify-image-refresh.php` |
| `Ilove_Img_Wm_Plugin::register_image_version_filters(): void` | func | `admin/Ilove_Img_Wm_Plugin.php` | `admin/Ilove_Img_Wm_Plugin.php` (`admin_init`), `tests/manual/verify-image-refresh.php` |
| `Ilove_Img_Wm_Plugin::version_attachment_image_src( $image )` / `version_image_srcset( $sources )` / `version_attachment_for_js( $response )` | func (filter callbacks) | `admin/Ilove_Img_Wm_Plugin.php` | WordPress core filters |
| `<span class="iloveimg-wm-image-urls" hidden data-iloveimg-wm-image-urls="{base→versioned}">` | markup contract | `admin/Ilove_Img_Wm_Resources.php` | `dev/js/common/rowStatus.js` |
| `applyFragment( $td, html )` (same signature, now also refreshes row images) | func | `dev/js/common/rowStatus.js` | `dev/js/watermark/index.js`, `dev/js/bulk/index.js` |

## File Changes

| File | Action | Description |
|------|--------|-------------|
| `admin/Ilove_Img_Wm_Resources.php` | Modify | Add `IMAGE_VERSION_ARG`, `get_upload_path_from_url()`, `get_file_version()`, `add_version_to_url()`, `render_image_urls()` and `render_watermark_done_fragment()`. Update the `render_overview_counts()` docblock. |
| `admin/Ilove_Img_Wm_Plugin.php` | Modify | Add `register_image_version_filters()` (called from `admin_init()`) and the three filter callbacks. Both AJAX done branches (`ilove_img_wm_library` success, `ilove_img_wm_library_is_watermarked` status 2) call `render_watermark_done_fragment()`. |
| `admin/Ilove_Img_Wm_Process.php` | Modify | `resolve_source_path()` delegates to `Resources::get_upload_path_from_url()`, so versioned URLs resolve. `resolve_overlay_path()` drops its now-redundant step 2 and keeps step 1 plus the `attachment_url_to_postid` fallback. |
| `dev/js/common/rowStatus.js` | Modify | Add the private `refreshRowImages( $td, html )` and call it from `applyFragment()` after the swap. Update the header comment with the new span contract. |
| `dev/js/common/backup/restoreFile.js` | Modify | Delegated click binding on `document` with the selector `.iloveimg-watermark.iloveimg_restore_button_wrapper .iloveimg_restore_button`. |
| `tests/manual/verify-image-refresh.php` | Modify | Register the version filters. Per step, assert that the versioned URL carries a numeric `iloveimg_v` that changes whenever the file's sha changes, that every srcset candidate is versioned, and that the done fragment carries the URL map and the restore button. Fetch the versioned URL for layer 2. |
| `CHANGELOG.md` | Modify | `[Unreleased]` → `### Fixed` entry for IA209875-1562. |

`dev/js/watermark/index.js`, `dev/js/bulk/index.js` and `dev/js/main.js` need no changes.
`assets/` is rebuilt with `npm run build` and is gitignored.

## New Modules

None

## Test Strategy

| Component | Test type | Key scenarios | Notes |
|-----------|-----------|---------------|-------|
| `tests/manual/verify-image-refresh.php` | manual integration (WP-CLI, real API) | See "Probe update" below. | Uses API quota; needs backup enabled; dedicated test image. |
| Version helpers + filters | manual integration (probe and `wp eval`) | Missing file gives no param and no warning. A URL with `?foo=1` keeps `foo` and gains `iloveimg_v`. Applying twice leaves a single `iloveimg_v`. A mime icon URL (`$icon=true`, non-image) is unchanged. A `-scaled` attachment versions the `-scaled` file. A srcset with `$attachment_id = 0` is still versioned. An https `is_ssl` srcset base still maps. A URL with a `..` segment maps to `''`. | Quick checks with `wp eval` after `( new Ilove_Img_Wm_Plugin() )->register_image_version_filters();` |
| Watermark paths (browser) | manual e2e | See "Browser checklist" below. | Chrome DevTools Network with **"Disable cache" OFF**. Run `npm run build` first. |
| Quality gates | static | `vendor/bin/phpcs -s ./`, `vendor/bin/phpstan analyse --memory-limit=-1`, `npm run build` | No PHPUnit or JS test framework exists; adding one is out of scope. |

### Probe update (`tests/manual/verify-image-refresh.php`)

- Call `( new Ilove_Img_Wm_Plugin() )->register_image_version_filters()` at start-up. Then
  `Process::watermark()` receives `?iloveimg_v=` srcs, which exercises the `resolve_source_path`
  fix: a regression shows up as `FAIL same` on disk for configured sizes.
- Add a per-size `ver` column. It is FAIL when the versioned URL from `wp_get_attachment_image_src`
  has no numeric `iloveimg_v`, and FAIL when the size's sha changed in the step but its version did
  not.
- Add a per-step srcset check: every candidate of `wp_get_attachment_image_srcset( $id, 'full' )`
  carries `iloveimg_v`.
- After each WATERMARK, capture `render_watermark_done_fragment()` in an output buffer and assert two
  things. First, the `iloveimg-wm-image-urls` JSON maps each size to the current versioned URL.
  Second, `iloveimg_restore_button` is present when backup is on.
- Layer 2 fetches the versioned URL. Snapshot keys stay unversioned, so `$prev` validators still line
  up.
- Expected result: 0 FAIL. The layer-3 `heuristic` WARN remains, because headers are not changed, but
  it no longer matters since the URL changes.

### Browser checklist

Run each item on a dedicated image. For each, confirm the visible thumbnail and that the Network tab
shows a request for a new `iloveimg_v` URL.

1. Plugin submenu (Media › iLoveIMG Watermark), single **Watermark** click: the thumbnail shows the
   watermark without a reload, and the Restore button appears in the row.
2. `upload.php` list mode, single click in the status column: the `.media-icon` thumbnail and its
   srcset update.
3. Status poller: start a watermark, reload while it is in flight (status 1), and wait. The
   page-load poller resolves and the thumbnail updates.
4. Transport-error fallback: throttle or kill the trigger request in DevTools. The poll fallback
   resolves and the thumbnail updates.
5. Bulk form on `upload.php` (bulk action "Watermark") with 3 rows: each row's thumbnail updates as
   that row finishes.
6. Bulk "Apply" on the plugin submenu with 3 rows: same expectation as item 5.
7. **Watermark all** on the plugin submenu: every finished row updates and failed rows keep their
   thumbnail.
8. Failure: for example, temporarily log out of the iLoveIMG account or break the keys. The error is
   shown and the thumbnail is unchanged.
9. Restore on a row that was watermarked in-page, without a reload. The click works because of the
   delegated binding, and after the reload the original image shows on the first load.
10. Restore from a page-load row, and from the attachment edit screen (`post.php`). The original
    image shows on the first reload.
11. Restore all from settings: after the reload every image shows its original. Ticket case 2.
12. Restore, then watermark again: the new watermark shows immediately. Ticket case 3.
13. Auto-watermark on upload: upload, wait, reload the library. The watermarked image shows on the
    first reload.
14. Grid mode and attachment modal after a watermark: the reload shows the watermarked image. The
    "File URL" field has **no** `iloveimg_v`.
15. Front end: a post showing the image has no `iloveimg_v` in `src` or `srcset`.
16. Unauthorized restore: a user without permission, or a tampered nonce, is still rejected with the
    same response as before.

### Accepted limitations and follow-ups (not in this change)

- **Block editor insertion.** Images inserted through the media modal in the block editor take
  `sizes[*].url`, so a stored `src` may carry a frozen `iloveimg_v`. This is harmless: static servers
  ignore the query, and core srcset matching uses `str_contains`.
- **Front-end admin-ajax.** Front-end requests that go through admin-ajax also get versioned URLs.
- **CDN-rewritten URLs.** URLs rewritten to a CDN host get no version.
- **Silent skip of sizes.** `Process::watermark()` still reports success when every size was skipped
  as an invalid source (`Process.php:198-199`, `:219-220`). This change removes the known trigger,
  but making that case an error is a separate no-silent-failure follow-up.
- **Sibling plugin.** Mirror this change in `iloveimg-wp-compress`, including the `applyFragment()`
  placement.
