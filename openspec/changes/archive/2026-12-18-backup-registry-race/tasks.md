# Tasks: Reliable backups and Restore across Watermark and Compress

Branch: `fix/backup-registry-race` in **both** repos (`iloveimg-wp-watermark`, `iloveimg-wp-compress`).
Paths are relative to `wp-content/plugins/`. Source of truth: `design.md` (decisions, algorithms,
contracts), `specs/image-backup/spec.md` (behavior), `exploration.md` (evidence and the runtime
reproduction).

Reconciliation: spec ↔ design reconciled, no divergences. Every spec requirement maps to a design
decision and a File Change.

Correction to `design.md § File Changes`: `assets/js/` is **not** tracked in either repo
(`git ls-files assets/js` is empty). JS is rebuilt with `npm run build` and the build output is never
committed. Both plugins autoload `admin/` with PSR-4, so the new classes need no autoload
regeneration.

## Phase 1: Foundation (shared contract)

- [x] 1.1 In `iloveimg-wp-watermark/ilove-img-watermark.php`, add `define( 'ILOVE_IMG_WM_BACKUP_SCHEMA', 2 )` next to the other constants [declares:WM_BACKUP_SCHEMA]
- [x] 1.2 In `iloveimg-wp-compress/ilove-img-compress.php`, add `define( 'ILOVE_IMG_COMPRESS_BACKUP_SCHEMA', 2 )` next to the other constants [declares:CP_BACKUP_SCHEMA]
- [x] 1.3 Create `iloveimg-wp-watermark/admin/Ilove_Img_Wm_Backup.php` (namespace `Ilove_Img_Wm`, static class) implementing every method in `design.md § Contracts` and the decisions it references. It covers:
  - the `INSERT IGNORE` claim and its release, with a 60 s stale reclaim;
  - `ensure_backup` (10 s wait, 250 ms poll, result codes);
  - `mark_processed` and `is_processed`, which also count the legacy result metas;
  - `has_backup`;
  - `get_backup_path`, which rejects `..`, absolute paths and symlinks that resolve outside the folder;
  - `restore`: in-flight 409, copy, md5 verify, regenerate while the record exists, cleanup last, a `WP_Error` on every failure;
  - `get_restorable_ids`: records ∪ legacy in compat mode, ascending;
  - `clear_all`, which keeps the processed markers;
  - `delete_for_attachment`;
  - `maybe_migrate`: `admin_init` only, not AJAX, sibling-schema gate, migration lock, `_legacy` copy;
  - the compat-mode legacy list helpers and `is_enabled()`.

  `$wpdb` raw queries use `prepare()`, and the code must run on PHP 7.4 (no PHP 8.0+ only functions) [declares:iloveimg_backup] [declares:iloveimg_processed] [declares:backup_lock] [declares:migration_lock] [declares:legacy_copy] [declares:WmBackupAPI] [consumes:CP_BACKUP_SCHEMA]
- [x] 1.4 In `iloveimg-wp-watermark/admin/Ilove_Img_Wm_Resources.php`, make `regenerate_attachment_data()` return `bool` (false when metadata generation fails or returns a `WP_Error`). Existing callers stay compatible [declares:WmRegenerateBool]
- [x] 1.5 Create `iloveimg-wp-compress/admin/Ilove_Img_Compress_Backup.php` as a line-for-line mirror of `Ilove_Img_Wm_Backup.php`. Differences:
  - namespace `Ilove_Img_Compress`;
  - `ILOVE_IMG_COMPRESS_*` constants;
  - text domain `iloveimg`;
  - the sibling gate reads `ILOVE_IMG_WM_BACKUP_SCHEMA`;
  - calls `Ilove_Img_Compress_Resources`.

  Shared key names must be identical [consumes:iloveimg_backup] [consumes:iloveimg_processed] [consumes:backup_lock] [consumes:migration_lock] [consumes:legacy_copy] [consumes:WmBackupAPI] [consumes:WM_BACKUP_SCHEMA] [declares:CpBackupAPI]
- [x] 1.6 In `iloveimg-wp-compress/admin/Ilove_Img_Compress_Resources.php`, make `regenerate_attachment_data()` return `bool`, as in 1.4 [declares:CpRegenerateBool]

## Phase 2: Core wiring (Watermark)

- [x] 2.1 In `iloveimg-wp-watermark/admin/Ilove_Img_Wm_Process.php`, replace the backup block (the `iloveimg_images_to_restore` read, `rcopy` and option write, ~lines 166-180):
  - call `Ilove_Img_Wm_Backup::ensure_backup( $images_id )`;
  - on `WP_Error`, set status 0, delete `iloveimg_watermark_started` and return the error array, without touching the file;
  - otherwise call `mark_processed()` before the size loop [consumes:WmBackupAPI]
- [x] 2.2 In `iloveimg-wp-watermark/admin/Ilove_Img_Wm_Plugin.php`, change these handlers:
  - `ilove_img_restore`: check the action-bound nonce `iloveimg_watermark_nonce` plus `upload_files` and `edit_post( $id )`, delegate to `Backup::restore()`, and map the `WP_Error` code to 404/409/500 JSON;
  - `ilove_img_wm_restore_all`: keep `manage_options` and `check_ajax_referer`, take a `cursor` (absint), restore batches of 10 via `get_restorable_ids( $cursor, 11 )`, and return `{done, cursor, restored, failed[]}`;
  - `ilove_img_wm_clear_backup`: keep the existing checks and return JSON from `clear_all()`;
  - `process_attachment`: replace the legacy-option guard with `Backup::has_backup()`;
  - `cleanup_on_delete`: delegate to `delete_for_attachment()`;
  - `admin_init`: call `Backup::maybe_migrate()` [consumes:WmBackupAPI] [declares:wm_restore_endpoint] [declares:wm_restore_all_endpoint] [declares:wm_clear_endpoint]
- [x] 2.3 In `iloveimg-wp-watermark/admin/Ilove_Img_Wm_Resources.php`, change `render_button_restore()`:
  - show the button only when `Backup::get_backup_path()` is non-null, with no backup-toggle check;
  - the hidden nonce field carries `wp_create_nonce( 'iloveimg_watermark_nonce' )`;
  - when `is_processed()` and there is no backup, render the escaped, translatable note "Original not available to restore" [consumes:WmBackupAPI] [consumes:wm_restore_endpoint] [declares:wm_wired]
- [x] 2.4 In `iloveimg-wp-watermark/admin/views/watermark.php`, enable "Restore all" and "Clear backup" (~lines 501, 505) when `Ilove_Img_Wm_Resources::get_size_backup() > 0`, whatever the backup toggle [declares:wm_view]

## Phase 3: Core wiring (Compress, mirror of Phase 2)

- [x] 3.1 In `iloveimg-wp-compress/admin/Ilove_Img_Compress_Process.php`, replace the backup block (~lines 92-105) with `Ilove_Img_Compress_Backup::ensure_backup()` (abort on `WP_Error`: status 0, delete `iloveimg_compress_started`, return the error) and `mark_processed()`, as in 2.1 [consumes:CpBackupAPI]
- [x] 3.2 In `iloveimg-wp-compress/admin/Ilove_Img_Compress_Plugin.php`, make the same handler changes as 2.2, using the `iloveimg_compress_nonce` action and the `ilove_img_compress_*` actions. Also register delete cleanup with `add_action` instead of `add_filter`, delegating `before_delete_attachment` to `delete_for_attachment()` [consumes:CpBackupAPI] [declares:cp_restore_endpoint] [declares:cp_restore_all_endpoint] [declares:cp_clear_endpoint]
- [x] 3.3 In `iloveimg-wp-compress/admin/Ilove_Img_Compress_Resources.php`, make the same `render_button_restore()` change as 2.3, with the nonce from `wp_create_nonce( 'iloveimg_compress_nonce' )` [consumes:CpBackupAPI] [consumes:cp_restore_endpoint] [declares:cp_wired]
- [x] 3.4 In `iloveimg-wp-compress/admin/views/compress.php`, enable "Restore all" and "Clear backup" (~lines 157, 159) when `get_size_backup() > 0`, as in 2.4 [declares:cp_view]

## Phase 4: Client (JS, both plugins)

- [x] 4.1 In `iloveimg-wp-watermark/dev/js/common/backup/restoreAllFiles.js`, POST `{action, nonce, cursor}` in a loop until `done`. Collect `failed[]`, then either show the failures (id and message) or reload on full success. Show request errors and never ignore them silently [consumes:wm_restore_all_endpoint] [declares:js1]
- [x] 4.2 In `iloveimg-wp-watermark/dev/js/common/backup/clear.js`, show the server error message from the JSON response when the request fails [consumes:wm_clear_endpoint] [declares:js2]
- [x] 4.3 In `iloveimg-wp-compress/dev/js/common/backup/restoreAllFiles.js`, make the same change as 4.1 [consumes:cp_restore_all_endpoint] [declares:js3]
- [x] 4.4 In `iloveimg-wp-compress/dev/js/common/backup/clear.js`, make the same change as 4.2 [consumes:cp_clear_endpoint] [declares:js4]
- [x] 4.5 Run `npm run build` in both plugins and confirm it succeeds. The `assets/` output is not committed [consumes:js1] [consumes:js2] [consumes:js3] [consumes:js4] [declares:js_built]

## Phase 5: Testing

- [x] 5.1 Create `iloveimg-wp-watermark/tests/manual/verify-backup-registry.php`. It is a no-API `wp eval-file` probe with sub-commands covering every row of `design.md § Test Strategy`:
  - claim concurrency, run as `seq 10 | xargs -P10`;
  - stale claim;
  - processed marker, including the legacy meta;
  - byte-identical restore through the real AJAX handler (with `wp_send_json` neutralised);
  - same basename;
  - missing backup leaves state unchanged;
  - path safety: `..`, absolute paths, symlinks;
  - in-flight guard returning 409;
  - Restore all, including interruption, with no auto re-dispatch;
  - migration with both JSON encodings, idempotence and the sibling gate.

  Each check prints PASS or FAIL, and the probe exits non-zero on any FAIL [consumes:WmBackupAPI] [consumes:wm_restore_endpoint] [consumes:wm_restore_all_endpoint] [declares:probe1]
- [x] 5.2 Update `iloveimg-wp-watermark/tests/manual/verify-image-refresh.php`: `ilove_img_wm_refresh_has_backup()` reads the record through `Ilove_Img_Wm_Backup::get_backup_path()`, and the probe compares the sha1 of the original with the restored file [consumes:WmBackupAPI] [declares:probe2]
- [x] 5.3 Create `iloveimg-wp-compress/tests/manual/verify-backup-registry.php` as a mirror of 5.1. When Watermark is active, it also runs WM and CP `ensure_backup()` in parallel against the same ID and expects exactly one backup [consumes:CpBackupAPI] [consumes:WmBackupAPI] [consumes:cp_restore_endpoint] [consumes:cp_restore_all_endpoint] [declares:probe3]
- [x] 5.4 In `iloveimg-wp-compress/tests/manual/verify-image-refresh.php`, replace the `pre_option_iloveimg_images_to_restore` fakes (~lines 268-276, 352) with seeding and removing a real `iloveimg_backup` record [consumes:CpBackupAPI] [declares:probe4]
- [x] 5.5 Run phpstan and phpcs in both plugins with the existing configs (`phpstan.neon`, `phpcs.xml`), and fix any findings in the touched files [consumes:wm_wired] [consumes:cp_wired] [consumes:wm_view] [consumes:cp_view] [consumes:js_built] [consumes:probe1] [consumes:probe2] [consumes:probe3] [consumes:probe4] [declares:static_gates]

## Phase 6: Documentation

- [x] 6.1 Add an entry under `[Unreleased]` in `iloveimg-wp-watermark/CHANGELOG.md` covering:
  - the backup registry and Restore fixes;
  - the Restore authorization hardening;
  - "update Watermark and Compress together";
  - the one-line WP-CLI rollback that restores `iloveimg_images_to_restore` from `iloveimg_images_to_restore_legacy` [consumes:static_gates]
- [x] 6.2 Add the equivalent changelog entry to `iloveimg-wp-compress/readme.txt` (Compress has no `CHANGELOG.md`) [consumes:static_gates]

## Phase 7: Verify fixes (round 5)

- [x] 7.1 Fix R1-SEC1: in both plugins, protect the `iloveimg_backup` and `iloveimg_processed` meta keys with an `is_protected_meta` filter, registered on every request (not only in admin), so custom-field writes (wp_ajax_add_meta, REST, etc.) cannot set them
- [x] 7.2 Fix R1-CR6: in both plugins, register the `delete_attachment` cleanup hook outside `admin_init` so deletes via REST, WP-CLI and cron also remove the backup
