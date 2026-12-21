# Exploration: bulk-skip-processed (watermark)

Sibling change: `iloveimg-wp-compress/openspec/changes/bulk-skip-processed/` (same bug, mirrored code).
Base branch: `fix/backup-registry-race` (per-attachment backup registry, commits e320103 + 2c918c4).

## Bug

The native media-library bulk action "Watermark" applies the watermark again to images that already have it.
The single-row action cannot, because the row hides its button. Reported consequence: double watermark and,
for images without a Restore button, the watermarked file stored as the "original", so restore keeps the mark.

## Root cause (verified)

1. **No "already watermarked" guard on the server.** `Ilove_Img_Wm_Plugin::ilove_img_wm_library()`
   (admin/Ilove_Img_Wm_Plugin.php:278-296) checks only nonce, `upload_files` and `edit_post`, then calls
   `Ilove_Img_Wm_Process::watermark()`. It checks MIME, configured sizes, the site-wide queue gate and the same-id
   compress status, then sets status=1 and runs the API job (admin/Ilove_Img_Wm_Process.php:129-177). The
   `ensure_backup()` result `exists` / `skipped_processed` is checked only with `is_wp_error()`, so the job continues.
2. **Each re-run stacks a watermark.** The API input is the file currently on disk (Process.php:182-217).
3. **The client sends every checked ID.** `dev/js/bulk/index.js:41-45` has no state filter, and in-flight rows
   (disabled button) are included too.
4. **"Watermarked copy saved as original" is a `master` bug, already fixed by the base branch.** On `master`,
   watermark copies the file to the backup folder whenever the ID is not in `iloveimg_images_to_restore`, with no
   processed check (`git show master:admin/Ilove_Img_Wm_Process.php`:90-102). On this branch `ensure_backup()`
   creates a backup only when the image is not processed and never overwrites one (admin/Ilove_Img_Wm_Backup.php:135-159,
   473-546). Remaining effect on this branch: the stacked watermark. An image first watermarked with backups
   disabled stays without an original (accepted trade-off, archive `2026-12-18-backup-registry-race/design.md:146-149`).

## Other relevant findings

- **"Already watermarked" has four definitions** (conflict):
  - status `== 2`: own-page SQL (Media_List_Table.php:226) and `show_media_info` (Plugin.php:687).
  - `iloveimg_watermark` meta with sizes: button visibility and "Watermark all" (Resources.php:286-301, 464-472).
  - `Backup::is_processed()`: shared marker OR either plugin's result meta (Backup.php:188-192). It is cross-plugin,
    so it is true for an image that is only compressed.
- **Status is unreliable as a skip predicate.** `process_attachment()` resets it to 0 on metadata regeneration
  (Plugin.php:507). The gate-busy branch downgrades a status-2 row to 3, then to 0 (Process.php:135-139, 236-240).
  The `iloveimg_watermark` meta is deleted only by Restore (Backup.php:267-285).
- **Auto-watermark gate uses `has_backup()`**, not processed state (Plugin.php:515). A processed image with no
  record is re-dispatched on metadata regeneration, and the loopback calls the same AJAX action.
- **No per-attachment lock on the job.** The queue lock is released before the API work (Process.php:159), so the
  same ID can run twice.
- **Restore clears all state**, so a restored image can be watermarked again.
- **Client contract:** the trigger returns the done fragment (marker `a.iloveimg_sizes_watermarked`), an in-flight
  div `.iloveimg_watermarking`, or `<p>error</p>`, all HTTP 200. The poll endpoint returns 202 while in flight.
  `runQueue` resolves only `{ succeeded, failed }`, with up to 5 re-queues.
- **DOM markers:** watermarked rows have `a.iloveimg_sizes_watermarked` and no `button.iloveimg-watermark`.
  Ineligible rows ("Sign up required" / "Go to settings") and non-image rows have neither, so "no button" is not
  "watermarked".
- **Empty selection after filtering:** returning without `preventDefault` falls to WP's native submit and the
  `js_required` redirect (Plugin.php:813-821).
- **Completion and summary logic is duplicated** in `dev/js/bulk/index.js:56-163` and
  `dev/js/watermark/index.js:291-398` ("Watermark all").
- **Build:** `npm run build` to `assets/js/main.min.js` (gitignored, built in CI). No JS lint or tests.
  Manual tests are WP-CLI PHP probes (`tests/manual/verify-backup-registry.php` covers the backup layer only).

## Out-of-scope observations (recorded, not addressed)

- Own-page bulk "Delete" is a no-op (Media_List_Table.php:151-155).
- The queue lock (`add_option`) is not atomic. A restore can race with a starting job.
- `project-map.yaml` is stale on restore_all and clear_backup auth.
