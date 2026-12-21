# Tasks: Bulk watermark skips already-watermarked images

Spec ↔ design reconciled, no divergences. Spec definitions were narrowed at review: "watermarked" means
`get_sizes_watermarked() > 0`, and "in flight" means status 1 within the timeout. Mirrored by
`iloveimg-wp-compress/openspec/changes/bulk-skip-processed/tasks.md`. Keep the marker, the return key and the queue
result shape identical in both repos.

## Phase 1: Infrastructure (server contract)

- [x] 1.1 In `admin/Ilove_Img_Wm_Process.php`, add two guard branches to `watermark()`, after the MIME check and
  before the credentials/size validation (which writes status 0), the queue lock and any status write.
  - Already watermarked: `Ilove_Img_Wm_Resources::get_sizes_watermarked( $id ) > 0`. Return
    `array( 'error' => false, 'skipped' => true, 'images' => $meta )`.
  - In flight: the private `is_job_in_flight( int $id ): bool` is true when status is 1 and
    `iloveimg_watermark_started` is younger than `ILOVE_IMG_WM_PROCESS_TIMEOUT`. Return an `error => true` result.
  - Neither branch writes anything.
  - Update the `@return` docblock.
  - `[declares:WmSkipResult]`
- [x] 1.2 In `admin/Ilove_Img_Wm_Plugin.php` `ilove_img_wm_library()`, echo `<span class="iloveimg-skipped" hidden></span>`
  after `render_watermark_done_fragment()` when `! empty( $images['skipped'] )`.
  - Keep the guard order (nonce → `upload_files` → `edit_post`) and the other branches unchanged.
  - `[consumes:WmSkipResult] [declares:SkipMarker]`

## Phase 2: Core Implementation (client)

- [x] 2.1 In `dev/js/common/rowStatus.js`, export `isSkippedFragment( data )`: a typeof-string guard plus
  `indexOf( 'iloveimg-skipped' ) !== -1`. Add a CONTRACT note in the header next to `isDoneFragment`.
  `[consumes:SkipMarker] [declares:isSkippedFragment]`
- [x] 2.2 In `dev/js/bulk/queue.js`, update the classification and the result.
  - Check `isSkippedFragment` before `isDoneFragment`. A skip calls `onFileDone( id, true, html )` and increments a
    new `skipped` counter.
  - Resolve `{ succeeded, failed, skipped }` on every path.
  - Update the JSDoc.
  - `[consumes:isSkippedFragment] [declares:QueueResult]`
- [x] 2.3 In `dev/js/bulk/index.js`, pre-filter and report skips.
  - For each checked checkbox, use `cb.closest( 'tr' )`. A row containing `a.iloveimg_sizes_watermarked` or
    `button.iloveimg-watermark[disabled]` adds to `preSkipped` and is not sent. Rows with neither (non-image,
    "Sign up required", "Go to settings") are still sent.
  - If something was checked but nothing is left after filtering, call `preventDefault()` and show an `info` notice
    (`'No images to watermark: the selected images are already watermarked or being processed.'`). If nothing was
    checked, keep today's behaviour.
  - Base the banner total on the IDs actually sent.
  - Build the summary from `skippedTotal = preSkipped + result.skipped`:
    - no skips: keep the two existing strings;
    - skips, no failures: `'%1$d watermarked, %2$d skipped.'`, type `success`, or `info` when `succeeded === 0`;
    - skips and failures: `'%1$d watermarked, %2$d skipped, %3$d failed.'`, type `warning`.
  - `translators:` comments, `iloveimg-watermark` text domain.
  - Do not change the `checkboxName` style.
  - `[consumes:QueueResult]`

## Phase 3: Testing

- [x] 3.1 Create `tests/manual/verify-bulk-skip.php`: a WP-CLI probe in the layout of
  `tests/manual/verify-backup-registry.php`.
  - Labelled PASS/FAIL checks with a non-zero exit on failure.
  - Snapshot the metas and options, and restore them in `finally`.
  - Abort if the attachment is not an accepted image.
  - No API calls. Prove it with `ilove_img_wm_completed` firing 0 times.
  - Labelled checks mapped to the spec:
    - (a) "Direct request for a watermarked image": the result is `error=false, skipped=true`. Status, `_started`,
      `iloveimg_processed`, backup record, `iloveimg_watermark` meta, and file hash and mtime of every size are
      unchanged.
    - (b) "Watermarked image while the processing queue is busy": the queue lock is held and status stays 2.
    - (c) "Watermarked image whose status was reset": status 0 with meta. Skipped.
    - (d) "Watermarked image without a backup, then restore": no record. Skipped, and no backup is created.
    - (e) "Bulk selection includes an image being watermarked": status 1, fresh start, no meta. Error result, nothing
      written.
    - (f) "Result with no watermarked size": all sizes `null`. Not skipped (configured sizes emptied temporarily so
      the job stops at size validation).
    - (g) "Image only compressed by the sibling plugin": `iloveimg_compress` set, no watermark meta. Not skipped
      (same technique as (f)).
  - `[consumes:WmSkipResult]`
- [x] 3.2 In `tests/manual/verify-bulk-skip.php`, add the handler checks.
  - Set `$_POST` id and imgnonce (`wp_create_nonce( 'iloveimg_watermark_nonce' )`), neutralise `wp_die` with the
    `wp_die_ajax_handler` filter, and capture output with `ob_start`.
  - Skip case: the output contains `iloveimg_sizes_watermarked` and `iloveimg-skipped`.
  - In-flight case: the output contains `iloveimg_watermarking` and not `iloveimg-skipped`.
  - "Unauthorized request for a watermarked image": with an invalid nonce, the output does not contain
    `iloveimg-skipped`.
  - `[consumes:SkipMarker]`
- [ ] 3.3 Run the quality gates: `vendor/bin/phpstan analyse --memory-limit=-1`, `vendor/bin/phpcs -s ./`,
  `php -l` on the changed PHP files and `npm run build`. Run the probe with `wp eval-file` against the local site if
  WP-CLI is available, and report the output.
  - Status (2026-12-21): static gates green; probe not run, by user decision. Accepted as risk in
    `verify-report.md` Round 2 (R1-SC1, R1-TST1).
- [x] 3.4 Manual browser checklist (user, after `npm run build`). Each line maps to a spec scenario:
  - [x] "Mixed selection": 3 clean and 2 watermarked → "3 watermarked, 2 skipped."; the watermarked ones keep a
    single watermark.
  - [x] "Only watermarked images selected": info notice, no `ilove_img_wm_library` request, no `js_required` redirect.
  - [x] "Selection includes an image changed after the page loaded": the row shows details and is counted as skipped.
  - [x] "Selection includes failures": the three-count warning notice.
  - [x] "Ineligible or non-image attachments in the selection": not counted as skipped.
  - [x] "Plugin's own media page": same behaviour on the own submenu (`images-filter`).
  - [x] "Skipped row after a bulk run": no spinner or disabled button left.
  - [x] "Single action on an image without a watermark", "Watermark all", "Restored image can be watermarked again"
    (single watermark), and auto-watermark on upload runs once (uses API credits; keep to 1-2 images).

## Phase 4: Cleanup / Documentation

- [x] 4.1 In `CHANGELOG.md` `[Unreleased]` → `### Fixed`, add: the bulk watermark action no longer re-watermarks
  already-watermarked images, and skipped images are reported in the summary.
