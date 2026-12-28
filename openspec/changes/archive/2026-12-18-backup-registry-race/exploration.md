# Exploration: backup-registry-race

The scope is the shared backup registry and the Restore, Restore all and Clear backup flows in both
plugins. Paths are relative to `wp-content/plugins/`. `WM` means `iloveimg-wp-watermark` and `CP`
means `iloveimg-wp-compress`.

## Root cause (confirmed by code reading)

The missing Restore button is not caused by browser caching. The button is rendered on the server,
and only when the attachment ID is in the option `iloveimg_images_to_restore`
(`WM admin/Ilove_Img_Wm_Resources.php:735-739`, `CP admin/Ilove_Img_Compress_Resources.php:640-644`).

Both plugins update that option with an unlocked read-modify-write:
- WM releases its queue lock at `Process.php:159` and only then reads and writes the option at
  `Process.php:167-179`.
- CP reads and writes it at `Process.php:92-104` and has no lock at all.

The option is autoloaded, so each request reads a per-request `alloptions` snapshot. That snapshot
is the only cache layer on this path.

What happens when an ID is lost:
1. The image has no Restore button.
2. Restore all skips it.
3. The next run backs up the already-processed file.
4. That copy overwrites the original, because backups are flat and keyed by basename
   (`WM ilove-img-watermark.php:64`, `Resources.php:135-147`).

## Other high-impact findings

- **`add_post_meta( ..., true )` is not atomic.** Core runs SELECT COUNT and then INSERT
  (`wp-includes/meta.php:95-103`), and postmeta has no UNIQUE key. `add_option` is not atomic either
  (correction found during design): core writes with `INSERT ... ON DUPLICATE KEY UPDATE`
  (`wp-includes/option.php:1144`). The WM queue lock at `Process.php:292-323` relies on it and has
  the same flaw. Core's own lock uses `INSERT IGNORE` (`class-wp-upgrader.php:1096`).
- **Status metas are not a reliable "already processed" signal.** `process_attachment` resets
  `iloveimg_status_*` to 0 on every `wp_generate_attachment_metadata` run (`WM Plugin.php:484`,
  `CP Plugin.php:436`). That includes restore's own regeneration. Restore also deletes these metas.
- **Restore can report success after a failed copy.** `rcopy` silently no-ops when the backup is
  missing, and `copy()` return values are never checked. Restore then clears the metas, deletes the
  backup and returns "restored successfully" (`WM Plugin.php:746-761, 330-337`;
  `CP Plugin.php:652-660, 694-709`).
- **Restore all probably re-dispatches auto-processing (inferred, not reproduced).** It deletes the
  option inside its loop (`WM Plugin.php:338`, `CP Plugin.php:662`). Regeneration then calls
  `process_attachment`, and with the list empty the auto-dispatch guard passes for items 2..n. It
  also leaves orphaned backups if the run is interrupted.
- **Single restore has no capability check.** It only checks an action-less nonce
  (`WM Plugin.php:728-732, 76`; `CP Plugin.php:676-680, 81`). The per-item endpoints use
  imgnonce + `upload_files` + `edit_post` (`WM Plugin.php:272-287`).
- **Clear backup wipes both plugins' backups.** Either plugin deletes the whole shared folder and
  the shared registry (`WM Plugin.php:357-359`, `CP Plugin.php:726-728`).
- **The backup toggle checks disagree.** Process uses `isset()`, the button uses `=== 'on'`, and
  the WM views (`watermark.php:501,505`) check only the WM option. Turning backup off hides Restore
  for existing backups.
- **Delete cleanup is a second unlocked read-modify-write.** WM `cleanup_on_delete` (`:820-833`) and
  CP `before_delete_attachment` (`:742-755`, registered with `add_filter`) both run on every delete.
- **A missing attachment breaks the backup paths.** When `get_attached_file()` returns false,
  `basename('')` makes the source the backup folder itself, and `rcopy` recurses into it.
- **The `-scaled` / `original_image` relationship is not handled.** Neither plugin references it.
  Whether regenerating after a restore keeps the link is unverified.
- **CP can clobber an in-flight status.** It writes queued status 3 unconditionally
  (`Process.php:183-187`); WM guards against overwriting status 1.
- **There is no version-gated upgrade routine.** `db_version` is written only at activation, and
  activation does not run on update. A one-time migration needs `admin_init` plus a DB flag.
- **There is no uninstall handler in either plugin.**

## Patterns to follow

- WM queue lock via `add_option` (not truly atomic, see above). Core's `INSERT IGNORE` lock is the reference.
- 120 s transient for dispatch dedupe (`WM Plugin.php:480-497`).
- Multisite-aware `Resources::update_option` (`WM Resources.php:793-824`, `CP :822-848`).
- Hook registration in `*_Plugin`, static helpers in `*_Resources`, processing in `*_Process`.
- Mirrored code in both plugins: `rcopy` and `rrmdir` are duplicated, by convention, and the two
  plugins share nothing in code.

## Tests and quality gates

- No PHPUnit or Jest.
- Manual probes, run with `wp eval-file`:
  - `WM tests/manual/verify-image-refresh.php` makes real API calls and does a restore round-trip,
    but does not compare restored bytes.
  - `CP tests/manual/verify-image-refresh.php` fakes the registry through `pre_option` filters and
    does no restore.
- CI (`.github/workflows/quality.yml`) runs phpstan level 5 and phpcs (WPCS).

## Open questions

- Does regenerating a restored `-scaled` file drop `original_image`?
- Does the restore-all re-dispatch happen at runtime?
- Does the SDK `download()` always overwrite the same file name?
- Is `$images_id` always an int at the strict `in_array` checks?
- Does multisite network activation run the activation hook per site (where the migration flag
  must live)?
- Not read in detail: CP JS restore-all and clear, `views/compress.php`, and the CP Serializer.

## Runtime confirmation (2026-12-18, local site)

QA's report was reproduced deterministically through **Restore all**. A plain upload race did not
reproduce it: 8 sequential uploads with auto-watermark registered all 8 IDs.

Setup: 8 uploads of the same photo (IDs 50–57), all watermarked, all in the registry, auto-watermark
and auto-compress on. Then Restore all (Watermark plugin). Result:

| What | Observed |
|------|----------|
| ID 50 (first item) | Restored, no status; attached file md5 = original (`931b4fea…`) |
| IDs 51–57 | Re-processed automatically: `iloveimg_status_watermark=2` **and** `iloveimg_status_compress=2` |
| Registry | `{52..57}`: **51 lost** (no Restore button, skipped by Restore all) |
| Backup of 51 (`DSC08323-2.jpg`) | 70871 bytes, md5 `6cd10685…` ≠ original: **a processed copy stored as the "original"** |
| Backups of 52–57 | md5 = original (correct by luck of timing) |

This confirms that restore_all deletes the registry inside its loop, and that the regeneration then
re-dispatches auto-watermark and auto-compress. It also confirms lost registry IDs between
concurrent jobs, and that a processed file can be backed up over the original. All three QA
symptoms come from a single Restore all.
