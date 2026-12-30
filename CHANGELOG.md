# Changelog — iLoveIMG Watermark

## [Unreleased]

### Added
- **The plugin version is now sent to the iLoveIMG API** as the `v` parameter, in the format
  `iloveimg-wp-watermark.<version>` (e.g. `iloveimg-wp-watermark.3.0.0`), on SDK requests, on login/register
  and on the account-data requests. `ilovepdf/iloveimg-php` is patched at install time
  (`patches/iloveimg-php-client-version.patch`, applied by `cweagans/composer-patches`) to add
  `Iloveimg::setClientVersion()`, which is re-set right before each task because the SDK static is shared with sibling iLove plugins.

### Changed
- **Text watermarks are now rendered to a PNG and sent as image elements**, because the
  iLoveIMG API's `type=text` watermark element returns `DamagedFile` for every request
  (proven exhaustively; see `openspec/changes/fix-watermark-php83-processing/watermark-api-finding.md`).
  The plugin now rasterises the configured text locally with PHP/GD (transparent PNG, size 72)
  and submits a `type=image` element — exactly as iloveimg.com's own watermark tool does.
  Confirmed working headlessly.

- **Image watermark uploads bytes instead of a URL** when the overlay image resolves to a
  local file (e.g. LocalWP `*.local` sites where `addFileFromUrl` is blocked). `addFileFromUrl`
  is used only as a fallback for external public URLs.

- **Bundled font cascade added** (`admin/fonts/`): `get_font_file()` tries bundled DejaVu TTFs
  first, then common system paths (Linux DejaVu/Liberation, Windows arial/times/cour, macOS),
  then falls back to GD's built-in bitmapped font so text always renders without a fatal.
  Font binary files are added separately; see `admin/fonts/README.md`.

### Fixed
- **The per-image summary now matches the detail and reports skipped and failed sizes**: it reads
  "Watermark applied to X of Y sizes" (X = sizes with the watermark applied, Y = sizes listed in the detail),
  followed by the number of skipped and failed sizes. Each detail row shows its outcome and reason (not selected
  in the settings, no file for that size, or the watermark service returned an error). Previously the count included
  sizes the detail showed as "Not applied". Sizes recorded by previous versions as not applied now show as "Skipped",
  and an image whose sizes were all recorded as not applied is no longer treated as already watermarked.
- **A failing size no longer discards the others**: the remaining sizes are still processed and the failed one is
  reported. When no size could be watermarked (all failed, or none has a file) the job ends with an error that
  names the cause, the image is not marked as watermarked and can be processed again.
- **Sizes WordPress did not generate (for example, images smaller than the size) are no longer watermarked onto the
  full image**: they are reported as skipped instead of stamping the original again and inflating the count.
- **Sizes that share one file are no longer watermarked twice**: when two sizes have the same dimensions (so the same
  file), the file is watermarked once and the other size is reported as skipped ("same file as another size").
- **The bulk watermark action no longer re-watermarks already-watermarked images**; skipped images
  are now reported in the bulk summary notice.
- **Images now refresh right after a watermark or Restore (IA209875-1562)**: image URLs shown in
  wp-admin carry an `iloveimg_v=<mtime>-<size>` parameter (derived from the file's modification time and
  size), so browsers load the new file instead of a stale cached copy, and the row thumbnail updates in place after an AJAX watermark.
- **The Restore button now works on rows updated in-page**, without reloading the page.
- **Watermarking now accepts versioned image URLs** (with a query string) when resolving the source file.

- **Backups no longer get lost or overwritten when images are processed concurrently** (Watermark and
  Compress together, or parallel jobs): each attachment now has its own backup record with an atomic claim,
  and the original is backed up before the first modification. Backups of same-named files in different
  upload folders no longer collide (new backups live under `iloveimg-backup/<subdir>/`, with the path stored
  in the `iloveimg_backup` post meta).
- **Restore is now verified and reports errors**: the restored bytes are checked, the backup is kept if
  anything fails, and failures are reported instead of silently succeeding. Restore all runs in resumable
  batches of 10 and lists the images that could not be restored. Clear backup reports failures too.
- **Restore, Restore all and Clear backup are available whenever backups exist**, regardless of the backup
  setting, which now only controls whether new backups are created. An "Original not available to restore"
  note is shown when there is nothing to restore.
- **Upgrade note: update Watermark and Compress together.** While Compress is still on an older version,
  its Restore cannot restore images backed up after this update (use Restore from Watermark instead).
  Existing backups are migrated automatically on the next admin page load, and a rollback copy is kept in the `iloveimg_images_to_restore_legacy` option.
  To roll back, reinstall the previous versions and run:
  `wp option update iloveimg_images_to_restore "$(wp option get iloveimg_images_to_restore_legacy)"`
  (items backed up after the upgrade stay under `iloveimg-backup/<subdir>/`).

### Security
- **Single-image Restore now requires the `upload_files` capability, edit permission on that attachment and
  an action-specific nonce.** Admin pages opened before the update need a refresh.
- **The `iloveimg_backup` and `iloveimg_processed` attachment meta keys are now protected**, so they can no longer be edited as custom fields.
