# Exploration: ia209875-1562-image-cache-busting

Jira: IA209875-1562

## Problem (confirmed)

After a watermark or a Restore, the admin keeps showing the previous version of the image for
minutes, or until the page has been reloaded several times.

Root cause measured with `tests/manual/verify-image-refresh.php` (3 iterations, 12 steps, 0 FAIL):

- **Layer 1, disk**: the file is overwritten immediately on every watermark and restore.
- **Layer 2, HTTP**: the server serves the new bytes immediately. Conditional requests revalidate
  correctly, with no wrong 304.
- **Layer 3, browser**: image responses carry `ETag` + `Last-Modified` but no `Cache-Control` or
  `Expires`, so browsers apply heuristic freshness (about 10% of the file's age). Watermark
  (`Ilove_Img_Wm_Process.php:212`, SDK `download()` into the same dir) and Restore (`rcopy()` +
  `regenerate_attachment_data()`) overwrite files **at the same URL**, so the browser reuses its copy
  without asking.

## Server side (PHP)

- The plugin registers **no** filter on attachment URLs (`wp_get_attachment_url`,
  `wp_get_attachment_image_src`, `wp_calculate_image_srcset`, `wp_prepare_attachment_for_js`). All
  URLs come from core at render time (`Ilove_Img_Wm_Plugin.php:76-89`).
- **Image URLs emitted by the plugin:**
  - `render_watermark_details()` (`Ilove_Img_Wm_Resources.php:333`) builds per-size links. It is used
    by the watermark AJAX success, `is_watermarked` (status 2), `show_media_info` and
    `get_status_of_column`.
  - The list-table thumbnail is rendered once on page load (`Ilove_Img_Wm_Media_List_Table.php:61`).
  - Restore, restore-all and clear-backup return only a message, never an image URL.
- **No existing meta works as a version.** Status and watermark metas are reset on every metadata
  regeneration, deleted on restore, and repeat earlier values (0 → 2 → absent), so a version built
  from them can revive an old cached URL. `iloveimg_watermark_started` is deleted on completion.
- **Viable version sources:**
  - **(a) `filemtime()` of the actual size file.** It changes on every overwrite: SDK download,
    `copy()` in `rcopy()` and core regeneration all write the file. It needs no new writes. The plugin
    already uses `filemtime()` to version its own assets (`Ilove_Img_Wm_Plugin.php:145,171`).
    Caveat: it has one-second resolution.
  - **(b) A dedicated monotonic meta.** It is written when a watermark completes and on restore, and
    never deleted by restore.
- **Hook coverage:**
  - Auto-watermark on upload (`process_attachment` → `async_watermark` → `watermark()`) overwrites
    files the same way.
  - The failure path can leave some sizes already overwritten without a status=2 transition
    (`Process.php:247-258`), so a bump that runs only on success misses that case. Option (a) covers
    it.
  - Restore logic is duplicated in `ilove_img_restore` (`Plugin.php:629-663`) and
    `ilove_img_wm_restore_all` (`Plugin.php:234-259`).
- **Safety:** `resolve_source_path()` strips query strings (`Process.php:337-372`), so a `?v=` on
  image URLs does not break watermarking.
- **Hook placement:** all attachment hooks live in `admin_init`, which runs in wp-admin and
  admin-ajax only. A filter registered there does not cover the front end.

## Client side (JS, `dev/js`)

- **Watermark paths** (single click, status poller, bulk form, `watermarkAll`) only swap the
  **status `<td>`** through `applyFragment()` (`common/rowStatus.js:34`). The thumbnail `<img>` sits in
  another column and is never refreshed.
- **Restore single and restore-all** end in `location.reload()` (`common/backup/restoreFile.js:51-55`,
  `restoreAllFiles.js:33-47`). With unchanged URLs, a reload can still show the heuristically cached
  image.
- **Restore button binding:** the restore button is bound directly at init (`restoreFile.js:8`).
  Buttons that arrive in swapped fragments don't respond until reload. The watermark button already
  uses delegated binding (`main.js`).
- **No `wp.media` / Backbone refresh** exists. `wp.media` is used only by the settings image picker.
- **Duplicated bulk UI:** `bulk/index.js` and `watermark/index.js` (`watermarkAll`) both implement the
  bulk UI, so a fix must land in both, or in the shared `rowStatus.js` seam.
- **Build:** run `npm run build` (gulp + rollup). `assets/` is gitignored, and no JS tests exist.

## Cross-cutting

- **`iloveimg-wp-compress`** has no cache-busting either and also overwrites in place (likely the
  same bug, not verified). This fix does not need mirroring for correctness, but a sibling change is
  advisable.
- **Unrelated finding (branch regression, already mitigated by a compress plugin pull):** the
  watermark task inherits the SDK `v` that the compress plugin brands at load. That causes a download
  400. A defensive `Iloveimg::setClientVersion( null )` before each task is advisable as a separate
  change.

## Open questions

1. Must front-end image URLs be cache-busted too, or only wp-admin, as the ticket describes?
2. Does core `wp_calculate_image_srcset()` keep a query string from the src? If not, srcset needs its
   own filter. To verify in design.
3. Is `filemtime` (one-second resolution) acceptable, or should a monotonic meta be used?

## Corrections and additions (design exploration, 2026-12-16)

- **Correction:** `resolve_source_path()` (`Process.php:337-343`) does **not** strip query strings;
  only `resolve_overlay_path()` (`:367-369`) does. A `?v=` on the src taken from
  `wp_get_attachment_image_src()` (`Process.php:184-195`) makes `file_exists` fail, every size is
  skipped silently and status=2 is still written. Must be fixed together with the URL filter.
- Core `image_downsize()` drops a `?v=` added via `wp_get_attachment_url` from intermediate sizes;
  size-accurate versioning needs `wp_get_attachment_image_src`, `wp_calculate_image_srcset` (candidates
  are built unversioned, `media.php:1591-1595`) and `wp_prepare_attachment_for_js` (`sizes[*].url`
  built from metadata, `media.php:4786-4799`).
- PHP stat cache: the watermark request reads mtimes before `download()` overwrites files, then renders
  the detail fragment in the same request — `clearstatcache(true, $path)` is needed before `filemtime()`.
- Watermark done fragments (`Plugin.php:207-209, 327-330`) contain no Restore button and no thumbnail
  URL. The hidden-span pattern of `render_overview_counts()` (`Resources.php:534-538`, parsed in
  `rowStatus.js:73-92`) is the precedent for passing data in the fragment.
- REST (`/wp/v2/media`, block editor) does not fire `admin_init`, so it is not covered. Decided out of
  scope: the ticket is about the Media Library and plugin screens.
- Unrelated finding (separate change): `ilove_img_wm_restore_all` deletes `iloveimg_images_to_restore`
  inside the per-item loop (`Plugin.php:245-254`), so with auto-watermark on, items after the first can
  be re-watermarked by `process_attachment` during regeneration.
