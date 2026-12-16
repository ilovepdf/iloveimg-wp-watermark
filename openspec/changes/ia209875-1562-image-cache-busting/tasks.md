# Tasks: Show the current image right after a watermark or Restore

Jira: IA209875-1562

Spec ↔ design reconciled, no divergences. Design decisions confirmed by the user on 2026-12-16
(`iloveimg_v` key, Restore button in done fragments, refresh inside `applyFragment()`).

## Phase 1: Foundation (version helpers)

- [x] 1.1 In `admin/Ilove_Img_Wm_Resources.php`, add the constant `IMAGE_VERSION_ARG = 'iloveimg_v'` and the static `get_upload_path_from_url( string $url ): string`. It drops the scheme on both sides, strips `?query` and `#fragment`, applies `rawurldecode`, requires the URL to start with `trailingslashit( wp_get_upload_dir()['baseurl'] )`, rejects any `..` segment, and returns `basedir . relative` or `''` (design § "How a URL maps to its file") [declares:IMAGE_VERSION_ARG] [declares:get_upload_path_from_url]
- [x] 1.2 In `admin/Ilove_Img_Wm_Resources.php`, add the static `get_file_version( string $path ): string`, which calls `clearstatcache( true, $path )` and returns `(string) (int) filemtime()` when `is_file`, or `''` otherwise with no warnings. Also add the static `add_version_to_url( string $url ): string`, which returns `$url` unchanged when the path or version is `''` and `add_query_arg( IMAGE_VERSION_ARG, $version, $url )` otherwise. It must be idempotent and keep the other query args [declares:get_file_version] [declares:add_version_to_url]
- [x] 1.3 In `admin/Ilove_Img_Wm_Resources.php`, add the static `render_image_urls( int $image_id ): void`. It echoes `<span class="iloveimg-wm-image-urls" hidden data-iloveimg-wm-image-urls="…"></span>` with `esc_attr( wp_json_encode( map ) )`, where the map goes from the URL without `?#` to the versioned URL, for `full` plus every `wp_get_attachment_metadata()['sizes']` key, using `wp_get_attachment_image_src()` + `add_version_to_url()`. The class name must not contain `iloveimg_watermarking` or `iloveimg_sizes_watermarked` [declares:render_image_urls]
- [x] 1.4 In `admin/Ilove_Img_Wm_Resources.php`, add the static `render_watermark_done_fragment( int $image_id ): void`, which calls `render_watermark_details()`, `render_button_restore()`, `render_overview_counts()` and `render_image_urls()`, in that order. Update the `render_overview_counts()` docblock to say it is called through this method [declares:render_watermark_done_fragment] [consumes:render_image_urls]

## Phase 2: Core implementation (PHP wiring)

- [x] 2.1 In `admin/Ilove_Img_Wm_Process.php`, make `resolve_source_path()` delegate to `Ilove_Img_Wm_Resources::get_upload_path_from_url()` so `?iloveimg_v=` srcs resolve. In `resolve_overlay_path()`, remove the now-redundant step 2 (the scheme/query/fragment/percent-decoding normalization) and keep step 1 plus the `attachment_url_to_postid` fallback, with the same behaviour [consumes:get_upload_path_from_url]
- [x] 2.2 In `admin/Ilove_Img_Wm_Plugin.php`:
  - Add the public `register_image_version_filters(): void`. It hooks `wp_get_attachment_image_src`, `wp_calculate_image_srcset` and `wp_prepare_attachment_for_js` at priority 10 with 1 arg, and `admin_init()` calls it.
  - Add the callbacks:
    - `version_attachment_image_src( $image )` versions `$image[0]` only when it is a non-empty string; `$image` may be `false`.
    - `version_image_srcset( $sources )` versions each `$sources[*]['url']`.
    - `version_attachment_for_js( $response )` versions only `$response['sizes'][*]['url']` and leaves the top-level `url` untouched.

  [consumes:add_version_to_url]
- [x] 2.3 In `admin/Ilove_Img_Wm_Plugin.php`, replace the `render_watermark_details()` + `render_overview_counts()` pairs in the `ilove_img_wm_library` success branch (~:207-209) and the `ilove_img_wm_library_is_watermarked` status-2 branch (~:327-330) with `Ilove_Img_Wm_Resources::render_watermark_done_fragment( $id )`. Keep every nonce and capability check unchanged [consumes:render_watermark_done_fragment]

## Phase 3: Integration (JS)

- [x] 3.1 In `dev/js/common/rowStatus.js`, add the module-private `refreshRowImages( $td, html )`:
  - Parse the `.iloveimg-wm-image-urls` span with `jQuery('<div>').html(html).find(...)`, the same way as `applyOverviewCounts`, and return when there is no span.
  - Run `JSON.parse` inside try/catch; on error, call `console.error` and return. Never swallow it silently.
  - For each `$td.closest('tr').find('img')`, rewrite `src` and each `srcset` candidate (split on `/,\s+/`) whose `url.split(/[?#]/)[0]` is a map key.

  Call it from `applyFragment()` after `$td.html( html )`, and document the span contract in the header comment.
- [x] 3.2 In `dev/js/common/backup/restoreFile.js`, replace the direct click binding with `jQuery( document ).on( 'click', '.iloveimg-watermark.iloveimg_restore_button_wrapper .iloveimg_restore_button', handler )`. Keep the handler body, nonce reading and `location.reload()` unchanged.

## Phase 4: Testing

- [x] 4.1 Update `tests/manual/verify-image-refresh.php`:
  - Call `( new Ilove_Img_Wm_Plugin() )->register_image_version_filters()` at start-up.
  - Add a per-size `ver` column. It is FAIL when there is no numeric `iloveimg_v`, and FAIL when the sha changed but the version did not.
  - Add a per-step srcset check: every candidate of `wp_get_attachment_image_srcset( $id, 'full' )` has `iloveimg_v`.
  - After each WATERMARK, capture `render_watermark_done_fragment()` and assert that the URL map matches the current versioned URLs and that `iloveimg_restore_button` is present when backup is on.
  - Make layer 2 fetch the versioned URL, while snapshot keys stay unversioned.
  - Update the header docs.

  [consumes:IMAGE_VERSION_ARG] [consumes:render_watermark_done_fragment]
- [x] 4.2 Run the quality gates and fix findings in the files of this change: `vendor/bin/phpcs -s ./`, `vendor/bin/phpstan analyse --memory-limit=-1` and `npm run build`. Do not run the probe; it consumes API quota and is run manually by the user.

## Phase 5: Documentation

- [x] 5.1 In `CHANGELOG.md`, add an `[Unreleased]` → `### Fixed` entry for IA209875-1562: images refresh right after a watermark or Restore, the Restore button works on rows updated in-page, and watermarking accepts versioned image URLs.

## Phase 6: Fix from the first probe run

- [x] 6.1 In `admin/Ilove_Img_Wm_Resources.php`, make `get_file_version()` return `<filemtime>-<filesize>` (both from one `stat()` after `clearstatcache( true, $path )`; `''` when the file is missing, with no warnings), so a same-second overwrite with different content still changes the version. Update the docblocks. In `tests/manual/verify-image-refresh.php`, make `ilove_img_wm_refresh_url_version()` and the `ver` check accept `^\d+-\d+$` instead of a numeric-only value, and update the header docs

## Phase 7: Review fixes (verify round 1)

> Note: tasks 1.2 and 4.1 and the design's probe/contract text describe a numeric `filemtime`
> version; since 6.1 the version is `<mtime>-<size>` (see design.md "Amendment").

- [x] 7.1 In `CHANGELOG.md`, describe the version as derived from the file's modification time and size (R1-CR1)
- [x] 7.2 In `admin/Ilove_Img_Wm_Resources.php` `get_upload_path_from_url()`, replace the `preg_split` segment check with `explode` on normalized separators, same behaviour (R1-CR2)
- [x] 7.3 In `tests/manual/verify-image-refresh.php`, add API-free self-checks for path mapping, query preservation, idempotency, missing file, out-of-uploads URL, srcset with `$attachment_id = 0`, and per-size srcset; reword the success verdict (R1-SC2, R1-CR4)
