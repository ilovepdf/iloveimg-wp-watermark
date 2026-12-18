# Apply Progress: backup-registry-race

## Batch 1 — 2026-12-18

### Completed
- [1.1] Define `ILOVE_IMG_WM_BACKUP_SCHEMA = 2` in `ilove-img-watermark.php`
- [1.2] Define `ILOVE_IMG_COMPRESS_BACKUP_SCHEMA = 2` in `ilove-img-compress.php`
- [1.4] WM `regenerate_attachment_data()` returns `bool`
- [1.6] CP `regenerate_attachment_data()` returns `bool`
- [2.4] WM view: Restore all / Clear backup gated on `get_size_backup() > 0`
- [3.4] CP view: Restore all / Clear backup gated on `get_size_backup() > 0`

### Files changed
- iloveimg-wp-watermark/ilove-img-watermark.php (modified)
- iloveimg-wp-watermark/admin/Ilove_Img_Wm_Resources.php (modified)
- iloveimg-wp-watermark/admin/views/watermark.php (modified)
- iloveimg-wp-compress/ilove-img-compress.php (modified)
- iloveimg-wp-compress/admin/Ilove_Img_Compress_Resources.php (modified)
- iloveimg-wp-compress/admin/views/compress.php (modified)

### Deviations
- 1.4: `regenerate_attachment_data()` also returns false (and skips `wp_update_attachment_metadata`) when generated metadata is empty, not only on `WP_Error`
- 1.6: same empty-metadata rule as 1.4, kept identical to WM

### Issues
None

---

## Batch 2 — 2026-12-18

### Completed
- [1.3] Create `Ilove_Img_Wm\Ilove_Img_Wm_Backup` (all Contracts methods)

### Files changed
- iloveimg-wp-watermark/admin/Ilove_Img_Wm_Backup.php (created)

### Deviations
- 1.3: legacy-list prune (restore/delete) and legacy IDs in `get_restorable_ids` apply whenever the legacy option exists, not only in compat mode; appending to the legacy list stays compat-mode only
- 1.3: `clear_all` removes the backup folder first and deletes records, legacy options and claim rows only after the folder is confirmed gone (partial failure keeps surviving backups restorable)
- 1.3: stale-claim reclaim deletes the lock row only if it still holds the stale value read, then retries `INSERT IGNORE` once (prevents double reclaim)
- 1.3: status 1 with no started-time meta is treated as stale, not busy (matches existing stalled-process cleanup)
- 1.3: extra `WP_Error` codes beyond the design (`invalid_backup_path`, `backup_folder_failed`, `backup_copy_failed`, `backup_record_failed`, `restore_copy_failed`, `restore_verify_failed`, `restore_regenerate_failed`, `clear_failed`); `ensure_backup` errors carry no HTTP status
- 1.3: missing `*_PROCESS_TIMEOUT` constant falls back to 300 s

### Issues
None

### Notes
- orchestrator: WP-CLI (`wp`) is not installed in this environment, so the `wp eval-file` probes in tasks 5.1-5.4 can be written but not executed here

---

## Batch 3 — 2026-12-18

### Completed
- [1.5] Create `Ilove_Img_Compress\Ilove_Img_Compress_Backup` (mirror of WM class)
- [2.1] WM processor calls `ensure_backup()` / `mark_processed()` before the size loop
- [2.2] WM handlers: hardened single restore, cursor Restore all, JSON Clear backup, `has_backup()` guard, delete cleanup, `maybe_migrate()` on `admin_init`
- [5.2] WM `verify-image-refresh.php` reads the record via `get_backup_path()`; backup sha1 compared to the original

### Files changed
- iloveimg-wp-compress/admin/Ilove_Img_Compress_Backup.php (created)
- iloveimg-wp-watermark/admin/Ilove_Img_Wm_Process.php (modified)
- iloveimg-wp-watermark/admin/Ilove_Img_Wm_Plugin.php (modified)
- iloveimg-wp-watermark/tests/manual/verify-image-refresh.php (modified)

### Deviations
- 2.2: `WP_Error` codes map to HTTP status via the error's `data['status']` (default 500) through a private `get_error_status()` helper, so `no_attached_file` returns 400 rather than a fixed 404/409/500 table
- 2.2: new translatable success string for Clear backup (`The backup was deleted.`)

### Issues
None

### Notes
- orchestrator: single Restore in WM returns 401 until 2.3 emits `wp_create_nonce( 'iloveimg_watermark_nonce' )` in `render_button_restore()` (scheduled in batch 4)
- orchestrator: CP composer has `optimize-autoloader`; run `composer dump-autoload` if an optimized classmap is shipped
- orchestrator: CP and WM Backup classes diff only in plugin-specific identifiers (26 line pairs, checked)

---

## Batch 4 — 2026-12-18

### Completed
- [2.3] WM `render_button_restore()`: gated on `get_backup_path()`, action-bound nonce, "Original not available to restore" note
- [3.1] CP processor calls `ensure_backup()` / `mark_processed()` before the size loop
- [3.2] CP handlers mirrored from 2.2; delete cleanup registered with `add_action( 'delete_attachment' )`
- [4.1] WM `restoreAllFiles.js` cursor loop with failure list
- [4.2] WM `clear.js` shows the server error message
- [5.1] WM probe `tests/manual/verify-backup-registry.php` (13 sub-commands)
- [5.4] CP `verify-image-refresh.php` seeds a real `iloveimg_backup` record instead of `pre_option` fakes

### Files changed
- iloveimg-wp-watermark/admin/Ilove_Img_Wm_Resources.php (modified)
- iloveimg-wp-watermark/dev/js/common/backup/restoreAllFiles.js (modified)
- iloveimg-wp-watermark/dev/js/common/backup/clear.js (modified)
- iloveimg-wp-watermark/tests/manual/verify-backup-registry.php (created)
- iloveimg-wp-compress/admin/Ilove_Img_Compress_Process.php (modified)
- iloveimg-wp-compress/admin/Ilove_Img_Compress_Plugin.php (modified)
- iloveimg-wp-compress/tests/manual/verify-image-refresh.php (modified)

### Deviations
- 2.3: the "Original not available to restore" note also requires `is_enabled()`, per design decision "Backup toggle governs creation only" (task text omitted it)
- 3.2: same `get_error_status()` mapping as 2.2 (HTTP status from error data, default 500)
- 5.1: ID-based sub-commands refuse to touch images with existing backup/processing state unless a positional `force` arg is given; `restore-all` and `migrate` abort if real backups / a real legacy registry exist; backup toggle forced on in-process only via `pre_option` filter
- 5.4: seeded backups live under `iloveimg-refresh-probe/<id>-<basename>` inside the backup folder so teardown only removes probe-created files

### Issues
- 4.1: PARTIAL (verification only) — no JS linter configured; worker ran `node --check` on `restoreAllFiles.js` only. Resolved by orchestrator: `node --check` on `clear.js` passes and JS field names match the PHP handler; marked complete
- gate: phpstan reports `is_wp_error( $metadata )` always false in `regenerate_attachment_data()` (WM Resources:777, same code in CP Resources:809), introduced by 1.4/1.6; to be fixed in 5.5
- gate: probes 5.1/5.2/5.4 not executed — WP-CLI not installed; first run must happen on the Local site

### Notes
- orchestrator: `Ilove_Img_Compress_Resources::rcopy` (and likely WM `rcopy`) no longer has callers; left in place, flag at verify
- orchestrator: CP Restore all / Clear backup are broken until 4.3/4.4 adapt the CP JS (batch 5)

---

## Batch 5 — 2026-12-18

### Completed
- [3.3] CP `render_button_restore()` mirrored from 2.3 (`iloveimg_compress_nonce`)
- [4.3] CP `restoreAllFiles.js` cursor loop with failure list
- [4.4] CP `clear.js` shows the server error message
- [5.3] CP probe `tests/manual/verify-backup-registry.php` (mirror of 5.1 plus `claim-cross` WM vs CP race)

### Files changed
- iloveimg-wp-compress/admin/Ilove_Img_Compress_Resources.php (modified)
- iloveimg-wp-compress/dev/js/common/backup/restoreAllFiles.js (modified)
- iloveimg-wp-compress/dev/js/common/backup/clear.js (modified)
- iloveimg-wp-compress/tests/manual/verify-backup-registry.php (created)

### Deviations
- 3.3: note requires `is_enabled()`, same as 2.3
- 5.3: `claim-cross <id> <n>` alternates WM/CP by parity of `<n>`; prints SKIP and exits 0 when the WM class is not loaded; claim log lines carry the plugin tag and `claim-check` requires both plugins to have participated after a cross run

### Issues
- gate: CP phpstan does not exclude `tests/manual`; the new probe yields 29 "unknown class WP_CLI" errors — resolve in 5.5
- gate: probes not executed — WP-CLI not installed

---

## Batch 6 — 2026-12-18

### Completed
- [4.5] `npm run build` succeeds in both plugins; bundles contain the new code; `assets/` output untracked in both repos

### Files changed
- None tracked (build output in `assets/js/` is git-ignored in both repos)

### Deviations
None

### Issues
None

---

## Batch 7 — 2026-12-18

### Completed
- [5.5] phpstan passes in both repos; phpcs clean on all tracked/touched PHP in both repos

### Files changed
- iloveimg-wp-watermark/admin/Ilove_Img_Wm_Resources.php (modified)
- iloveimg-wp-compress/admin/Ilove_Img_Compress_Resources.php (modified)
- iloveimg-wp-compress/phpstan.neon (modified)

### Deviations
- 5.5: `regenerate_attachment_data()` drops the `is_wp_error()` branch (phpstan: always false); returns false on empty metadata only, identical in both plugins
- 5.5: CP `phpstan.neon` now excludes `tests/manual` from analysis, mirroring WM (config change outside the design's File Changes)

### Issues
- gate: whole-repo phpcs reports ~10001 errors per repo, all in the untracked `.claude/` SDD tooling JS; with `.claude/` ignored phpcs exits 0 in both repos (orchestrator-verified). If `.claude/` is ever committed, exclude it in `phpcs.xml`

---

## Batch 8 — 2026-12-18

### Completed
- [6.1] WM `CHANGELOG.md` `[Unreleased]`: Fixed entries, upgrade note with rollback command, new `### Security` subsection
- [6.2] CP `readme.txt`: new `= Unreleased =` entry (Fixed, Security, upgrade note with rollback command)

### Files changed
- iloveimg-wp-watermark/CHANGELOG.md (modified)
- iloveimg-wp-compress/readme.txt (modified)

### Deviations
None

### Issues
None

---

## Batch 9 — 2026-12-18 (verify fixes)

### Completed
- [7.1] R1-SEC1: `is_protected_meta` filter (`protect_backup_meta`) for `iloveimg_backup` / `iloveimg_processed`, registered in both Plugin constructors (instantiated on every request by both bootstraps)
- [7.2] R1-CR6: `delete_attachment` cleanup registered in both Plugin constructors instead of `admin_init` (one registration per plugin)

### Files changed
- iloveimg-wp-watermark/admin/Ilove_Img_Wm_Plugin.php (modified)
- iloveimg-wp-watermark/CHANGELOG.md (modified)
- iloveimg-wp-compress/admin/Ilove_Img_Compress_Plugin.php (modified)
- iloveimg-wp-compress/readme.txt (modified)

### Deviations
None

### Issues
- runtime check: confirmed by the user from the Local site shell (PASS)
