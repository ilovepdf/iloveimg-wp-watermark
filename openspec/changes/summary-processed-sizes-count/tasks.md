# Tasks: Per-image size summary matches the detail and reports skipped/failed sizes

Spec ↔ design reconciled, no divergences (spec updated with the "size not generated" scenario, the "no size can be applied" outcome and legacy "skipped" wording found during design). Sibling: `iloveimg-wp-compress/openspec/changes/summary-processed-sizes-count/tasks.md`.

## Phase 1: Foundation

- [x] 1.1 In `admin/Ilove_Img_Wm_Resources.php` add the `SIZE_STATUS_*` / `SIZE_REASON_*` constants, `get_size_outcome()` (stored status first; legacy: truthy `watermarked` → applied, else skipped without reason) and `get_sizes_summary()`; make `get_sizes_watermarked()` return the applied count (signature unchanged) [declares:SizeOutcome]

## Phase 2: Core Implementation

- [x] 2.1 In `admin/Ilove_Img_Wm_Resources.php` rework `render_watermark_details()`: "Watermark applied to X of Y sizes" inside the unchanged `iloveimg_sizes_watermarked` anchor, sibling `iloveimg-wm-sizes-outcome` span with skipped/failed counts when > 0, per-row outcome + translated reason via private `get_outcome_label()`; all output escaped [consumes:SizeOutcome]
- [x] 2.2 In `admin/Ilove_Img_Wm_Process.php` record an outcome for every size in the design's order (not selected → no URL / non-`full` size with `$image[3]` false / invalid file → apply), add private `apply_watermark_to_file()` with a per-size try/catch logging via `get_error_message()` and recording `failed/api_error`, keep `watermarked` = 1 / null, and apply the job outcome (0 applied → status 0, no meta, error naming failed sizes or explaining nothing could be watermarked; result includes `images`); update the `watermark()` docblock [consumes:SizeOutcome]

## Phase 3: Testing

- [x] 3.1 Create `tests/manual/verify-size-summary.php` (WP-CLI probe, pattern of `tests/manual/verify-bulk-skip.php`, self-cleaning) covering the design § Test Strategy rows and spec scenarios: derivation incl. legacy `0`/`false`, rendering and escaping, X-of-Y and skipped/failed counts, skip gate, all-skipped writer paths without API; opt-in `--with-api` for the all-failed path, off by default [consumes:SizeOutcome]

## Phase 4: Documentation

- [ ] 4.1 Add the `CHANGELOG.md` `[Unreleased]` → Fixed entry described in design § File Changes and regenerate `languages/iloveimg-watermark.pot` with `npm run i18n:pot` — PARTIAL: CHANGELOG done; .pot pending (wp i18n make-pot cannot run in this environment)

## Phase 5: Verify round 1 fixes (see design § Round 2 Addendum)

- [x] 5.1 Writer: shared-file dedup with `$processed_paths` and new `SIZE_REASON_SHARED_FILE` constant + translated label in the Resources class; add the reason to the outcome derivation/label switch [declares:SharedFileReason]
- [x] 5.2 Backup: add `unmark_processed( int $id )` next to `mark_processed()` in the Backup class; writer records `$was_processed` / `$file_written` and removes the marker on every error exit when the job set it and wrote no file [consumes:SharedFileReason]
- [x] 5.3 Extend the manual probe in `tests/manual/` with the shared-file scenario (custom size with identical dimensions) and the marker scenarios (unprocessed image → no marker after a no-write failure; pre-existing marker kept), and force a known size set so assertions don't depend on the site's sizes [consumes:SharedFileReason]

## Phase 6: Verify round 2 fixes (see design § Round 3 refinement)

- [x] 6.1 `tests/manual/verify-size-summary.php`: the `intermediate_image_sizes` filter in `ilove_img_wm_sizes_probe_add_size_filters()` returns the known sizes plus the alias sizes, so groups (g) and (h) exercise the shared-file and failed-call paths; fix the header comment that says the hook count proves "no API call"
- [x] 6.2 `admin/Ilove_Img_Wm_Process.php`: on both error exits call `rollback_processed_marker()` before resetting `iloveimg_status_watermark` to 0
