# Design: Reliable backups and Restore across Watermark and Compress

Paths are relative to `wp-content/plugins/`. `WM` = `iloveimg-wp-watermark`, `CP` = `iloveimg-wp-compress`.
Both plugins ship the same contract. This document is the design for both; the sibling change
`iloveimg-wp-compress/openspec/changes/backup-registry-race/` reuses it.

## Technical Approach

The shared JSON list `iloveimg_images_to_restore` is replaced by a **per-attachment backup record**
(post meta `iloveimg_backup`, holding the backup's path relative to the backup folder). Only one
request can ever create the record for an attachment, because creation runs under a **per-attachment
claim** taken with `INSERT IGNORE` on `wp_options` (the same primitive WordPress core uses in
`WP_Upgrader::create_lock()`). No global read-modify-write of backup state remains on the hot path.

> **Correction to the exploration.** `add_option()` is **not** an atomic claim. Core runs
> `INSERT ... ON DUPLICATE KEY UPDATE` (`wp-includes/option.php:1144`), so two racers that both pass
> its `get_option()` pre-check both get a truthy result (1 or 2 affected rows). Core's own lock uses
> `INSERT IGNORE` for that reason (`wp-admin/includes/class-wp-upgrader.php:1096`). This design uses
> `INSERT IGNORE`. The existing WM queue lock (`Ilove_Img_Wm_Process::acquire_queue_lock()`) has the
> same flaw; it is out of scope here and listed as a follow-up.

All backup logic lives in one new static class per plugin, `Ilove_Img_Wm_Backup` and
`Ilove_Img_Compress_Backup`. The two files are identical except for namespace, constants and text
domain, so a reviewer can `diff` them. This follows the repo convention of mirroring code
(`rcopy`/`rrmdir` are already duplicated) without a shared package.

The flows that change:

1. **Backup creation** (`*_Process`): before the first byte of the attached file is modified, the
   processor calls `Backup::ensure_backup( $id )`. It returns `exists`, `created`,
   `skipped_processed` or `disabled`, or a `WP_Error`. On `WP_Error` the job aborts **without
   touching the file**. After it returns, the processor sets the persistent marker
   `iloveimg_processed`.
2. **Backup files** are stored at `iloveimg-backup/<uploads-subdir>/<basename>`. The name is made
   unique with `wp_unique_filename()`, so an existing file is never overwritten or adopted.
3. **Restore** (single and all) resolves the record to a path that is proven to be inside the backup
   folder. It copies the file back and verifies the bytes, then regenerates the metadata while the
   record still exists (which keeps the auto-dispatch guard closed). Only then does it clear the
   metas, the backup file and the record. Restore all works in cursor-based batches of 10, so it
   can be resumed.
4. **Compatibility and migration**: while the sibling plugin is active on an old version, the new
   code also reads the legacy list as a fallback and appends to it ("compat mode"). Once both
   plugins are on the new contract (or the sibling is not active), `admin_init` converts the legacy
   IDs into records that point at the existing flat files. It keeps a rollback copy under
   `iloveimg_images_to_restore_legacy` and deletes the legacy option.
5. **Endpoint hardening**: single Restore gets `upload_files` and `edit_post` checks plus an
   action-specific nonce. Restore all and Clear backup keep `manage_options` and their nonces, and
   now report failures to the UI.

## Architecture Decisions

### Decision: Per-attachment record in post meta `iloveimg_backup`

**Choice**: Post meta `iloveimg_backup` on the attachment. Its value is the backup path relative to
`<uploads basedir>/iloveimg-backup/` (for example `2024/05/photo.jpg`, or `photo.jpg` for migrated
legacy flat backups). The key is shared by both plugins.
**Alternatives considered**:
- Keep the shared option and wrap every RMW in a lock. The proposal rejected this: it keeps a
  global hot spot and the autoloaded `alloptions` snapshot.
- A custom table with `UNIQUE(attachment_id)`. That needs a schema, an upgrade routine and an
  uninstall routine, which is too heavy for two plugins with no upgrade framework.
- A JSON object in meta (path, plugin, time). This is YAGNI. Nothing reads the extra fields.

**Rationale**: Per-attachment state cannot lose other attachments' entries. Core deletes it
automatically with the attachment. It can be queried with an indexed `meta_key` scan for Restore
all. A relative path never trusts absolute paths from the DB, and the legacy flat layout is just a
path without a sub-directory, so readers need no special case.
**Reversible**: Partial. The previous versions do not read the record. The migration keeps the
legacy list copy for rollback (see the migration decision). The records are inert if left behind.

### Decision: Atomic create-once claim with `INSERT IGNORE` on `wp_options`

**Choice**: `Backup::claim( "iloveimg_backup_lock_{$id}" )` runs
`$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, time() ) )`.
The claim is acquired when the query affects 1 row. A claim older than 60 s is treated as stale
(the holder crashed). It is deleted and the insert is retried once, as in
`WP_Upgrader::create_lock()`. The claim is released with `delete_option()` right after the record
is written. The claim check reads the stored time with a direct `$wpdb->get_var()` rather than
`get_option()`, because `get_option()` can return stale `alloptions`/`notoptions` cache data.
**Alternatives considered**:
- `add_option()`: not atomic (see the correction above).
- `add_post_meta( ..., true )`: not atomic. Core runs SELECT COUNT and then INSERT, and postmeta
  has no UNIQUE key.
- MySQL `GET_LOCK()`: atomic and released when the connection closes, but it breaks behind
  connection-multiplexing proxies and SQLite drop-ins, and the codebase has no precedent for it.
- Holding the WM queue lock across the write: CP has no such lock, and that lock is itself not
  atomic.

**Rationale**: `wp_options.option_name` is UNIQUE, and `INSERT IGNORE` is a single statement, so
exactly one inserter wins on MySQL, MariaDB and the SQLite integration. Core already ships this
pattern. The rows are per blog on multisite, and they are short-lived (milliseconds).
**Reversible**: Yes. The lock rows are transient. Clear backup also purges leftovers
(`iloveimg\_backup\_lock\_%`).

### Decision: `ensure_backup()` algorithm (single writer, losers wait)

**Choice**: Inside `Backup::ensure_backup( int $id )`, until a 10 s deadline (polling every 250 ms):

1. If backups are disabled, return `disabled`.
2. Read the record fresh (`wp_cache_delete( $id, 'post_meta' )` first). If there is a record, or a
   legacy-list entry (compat mode), return `exists`.
3. If `is_processed( $id )`, return `skipped_processed`.
4. Try `claim()`. If it fails, sleep and go to step 2.
5. Holding the claim, check steps 2 and 3 again (double-checked). Then:
   - derive the relative path from `get_attached_file( $id, true )` relative to
     `*_UPLOAD_FOLDER`; when the file is outside uploads, use the flat basename;
   - validate the path;
   - run `wp_mkdir_p()` on the target directory;
   - pick a name with `wp_unique_filename()`;
   - `copy()` the file and verify that `filesize()` matches;
   - `update_post_meta( $id, 'iloveimg_backup', $rel )`;
   - in compat mode, also append `$id` to the legacy list;
   - release the claim and return `created`.
   On any failure, delete the partial file, release the claim and return a `WP_Error`.

If the deadline passes, return `WP_Error( 'backup_busy' )`. If the attached file is missing, return
`WP_Error( 'no_attached_file' )`. This fixes the `basename('')` case: the whole backup folder is no
longer copied.

**Alternatives considered**:
- A loser that fails the claim skips the backup and continues. It could then modify the file
  before the winner has copied it. That is unsafe.
- Use the backup file itself as the lock (`fopen( 'x' )`). The loser cannot tell whether the copy
  has finished, and `fopen` needs extra phpcs exceptions.

**Rationale**: The invariant is that no processor modifies an attached file until a backup exists
or the code has decided that none will be made. Every modifier goes through `ensure_backup()`, so
the first claimant always copies the pristine file. Copying takes milliseconds and the API round
trip takes seconds, so losers almost never wait.
**Reversible**: Yes. It is code only.

### Decision: Persistent "already processed" marker `iloveimg_processed`

**Choice**: Post meta `iloveimg_processed = 1`. Both processors write it right after
`ensure_backup()` succeeds and before the size loop, whatever the backup toggle says. Only Restore
deletes it. `is_processed( $id )` is true when the marker is set **or** when `iloveimg_watermark`
or `iloveimg_compress` (result metas, which only Restore deletes) are non-empty. The result metas
cover images processed before this release.
**Alternatives considered**:
- Status metas: they are reset to 0 on every `wp_generate_attachment_metadata`.
- Result metas only: they are written after the file is modified, so a crash or time-out
  mid-loop leaves a modified file with no signal.
- Writing the marker after the first download: that needs hooks in several download sites
  (WM loop, CP resize and compress).

**Rationale**: The marker closes two holes: a crash during processing, and "Clear backup, then
process again", which would otherwise back up a processed file as the "original". It has one known
false positive: when the API fails before modifying the file and backup is disabled, the image is
marked processed. The only effect is "no Restore offered" if backup is enabled later. That is the
safe direction.
**Reversible**: Yes. The meta is inert to old versions.

### Decision: Collision-free, never-overwrite backup paths

**Choice**: `iloveimg-backup/<subdir of _wp_attached_file>/<unique basename>`. The record stores the
actual name chosen. Legacy flat files stay where they are. Every path read from a record must pass
`is_safe_relative_path()`:
- not empty and no NUL;
- `validate_file( $rel ) === 0`;
- not `path_is_absolute()`;
- no `..` segment.

Then `get_backup_path()` requires that `realpath()` of the result exists and starts with
`realpath( BACKUP_FOLDER ) . '/'`. That blocks symlink escapes too.
**Alternatives considered**:
- A hash of the ID as the filename: it is not human-readable, and it diverges from the legacy
  layout.
- Overwriting on collision: that is today's bug.
- Adopting an existing unrecorded file: it could belong to a deleted attachment with the same path.

**Rationale**: WordPress guarantees that a path is unique within uploads at any moment, and
`wp_unique_filename()` handles orphans left by deletes that skipped cleanup (REST or CLI deletes do
not run `admin_init`).
**Reversible**: Yes. Files can be moved by script, and records are plain relative paths.

### Decision: Backup toggle governs creation only

**Choice**: `Backup::is_enabled()` is
`'on' === ( $wm['iloveimg_field_backup'] ?? '' ) || 'on' === ( $cp['iloveimg_field_backup'] ?? '' )`,
read from both plugins' options. It is used **only** by `ensure_backup()`.
- The Restore button, single Restore and Restore all depend only on whether a restorable backup
  exists.
- The "Restore All" and "Clear backup" buttons in `views/watermark.php` and `views/compress.php`
  are enabled when `get_size_backup() > 0`, without checking the toggle.
- When backups are enabled, the image is processed and there is no backup, `render_button_restore()`
  shows a short "Original not available for restore" note.

**Alternatives considered**:
- Keep the toggle gating Restore. Turning backup off would hide existing originals, as today.
- Per-plugin toggles: the backup is a single shared original, so this would be meaningless.

**Rationale**: It removes the drift between `isset` and `=== 'on'`. The serializer stores `'on'`,
so the two are equivalent in practice. Users can always reach originals that exist.
**Reversible**: Yes.

### Decision: Verified restore, deleting state only after success

**Choice**: `Backup::restore( int $id )` returns `true` or a `WP_Error` (codes with an HTTP status in
the error data):
1. `get_backup_path()`. If it is null: 404 `backup_missing` when a record or legacy entry exists,
   otherwise 404 `no_backup`. Nothing is mutated.
2. `get_attached_file()`. If it is empty: 400.
3. If either plugin's status is 1 and was started less than PROCESS_TIMEOUT ago: 409 `busy`. A
   restore under a live job would be overwritten by the job's download, and the record would be
   gone.
4. `copy( backup, target )`. On failure: 500. Then `md5_file` must match on both sides, otherwise
   500.
5. `Resources::regenerate_attachment_data( $id )`, which now returns `bool`. On failure: 500.
   The record and the backup are kept, so a retry is safe because the copy is idempotent. The
   record still exists during regeneration, so the `process_attachment` guard does not auto-dispatch.
6. Delete `iloveimg_status_watermark`, `iloveimg_watermark`, `iloveimg_status_compress`,
   `iloveimg_compress` and `iloveimg_processed`.
7. `wp_delete_file( backup )`. If the file still exists, `error_log` it (an orphan; Clear backup
   removes it).
8. `delete_post_meta( $id, 'iloveimg_backup' )`. In compat mode, also remove `$id` from the legacy
   list.

**Alternatives considered**:
- Delete first and restore after: today's behavior. It loses originals on failure.
- Keep the backup after a successful restore: disk growth, and a stale record.

**Rationale**: This meets "never silently succeed". The failure modes leave the system restorable.
Fixing the ordering also fixes the re-dispatch during Restore all.
**Reversible**: Yes.

### Decision: Restore all in cursor batches

**Choice**: `ilove_img_*_restore_all` accepts `cursor` (absint, default 0). It processes up to 10 IDs
from `Backup::get_restorable_ids( $cursor, 11 )`. That method returns the ascending union of
`SELECT post_id FROM postmeta WHERE meta_key='iloveimg_backup' AND post_id > %d` and, in compat
mode, the legacy IDs. The 11th ID is only used to tell whether more remain. The endpoint replies
`wp_send_json_success( { done, cursor, restored, failed: [ { id, message } ] } )`. The JS
(`restoreAllFiles.js`) loops while `! done`, collects the failures, then reloads, or shows the
failure list when there is one.
**Alternatives considered**:
- One request for everything (today): times out on large libraries and gives no error reporting.
- A time-boxed batch: non-deterministic and harder to test.
- A background job, such as cron: a new infrastructure pattern.

**Rationale**: Each item's record is removed only after its own successful restore, so an
interrupted run resumes when the user clicks again. The cursor skips items that failed, so the
loop always ends.
**Reversible**: Yes. The JS and the endpoint change together inside one plugin.

### Decision: Clear backup stays shared and is explicit about failure

**Choice**: `Backup::clear_all()` does the following:
- `delete_post_meta_by_key( 'iloveimg_backup' )`;
- deletes `iloveimg_images_to_restore` and `iloveimg_images_to_restore_legacy`;
- purges the `iloveimg\_backup\_lock\_%` rows;
- runs `rrmdir( BACKUP_FOLDER )`, then fails with a `WP_Error` if the folder still exists.

It keeps the `iloveimg_processed` markers. The endpoint returns JSON. `clear.js` shows the error
text next to the button on failure.
**Alternatives considered**: A per-plugin clear. The backup is the single pre-iLoveIMG original
that both plugins share, so "WM's backups" does not exist as a concept.
**Rationale**: Same scope as today, but it no longer fails silently. Keeping the markers is what
stops processed files from being backed up as originals after a clear.
**Reversible**: No for data. It deletes originals by design, after a confirmation dialog, as today.

### Decision: Delete cleanup without RMW

**Choice**: Both plugins hook `delete_attachment` with `add_action`. CP switches from `add_filter`.
The hook calls `Backup::delete_for_attachment( $id )`. That resolves `get_backup_path()` and deletes
the file, and in compat mode prunes the legacy list. The record meta is removed by core, because
`delete_attachment` fires before the postmeta is deleted. When both plugins run, the second call is
a no-op.
**Alternatives considered**: One plugin owns cleanup. That breaks when only one plugin is active.
**Reversible**: Yes.

### Decision: Mixed-version compatibility ("compat mode")

**Choice**: Each bootstrap defines a capability constant:
- `ILOVE_IMG_WM_BACKUP_SCHEMA = 2` in `ilove-img-watermark.php`;
- `ILOVE_IMG_COMPRESS_BACKUP_SCHEMA = 2` in `ilove-img-compress.php`.

`Backup::sibling_is_legacy()` is true when the sibling is active (its `*_BACKUP_FOLDER` constant is
defined) but its `*_BACKUP_SCHEMA` constant is not. In compat mode:
- readers fall back to the legacy list (an ID in the list with no record maps to
  `wp_basename( get_attached_file( $id ) )`);
- `ensure_backup()` also appends the new ID to the legacy list, so the old sibling does not back
  up the file a second time;
- restore, delete and clear prune or delete the legacy list.

The legacy fallback in readers is always on while the option exists. That is harmless after
migration, because the option is then gone. The legacy RMW stays racy in compat mode, exactly as
today. It is advisory only, because the records are authoritative for the new code.

**Accepted limitation (verify R1-CR1)**: new backups are always nested (`<subdir>/<name>`), but the
old sibling restores from the flat `iloveimg-backup/<basename>`. For backups created after the
upgrade, the old sibling's Restore silently does nothing: it reports success, clears its status metas
and drops the ID from the legacy list, yet the image stays processed. The new plugin's record and
nested file are left untouched, so Restore from the upgraded plugin still returns the original.
Appending to the legacy list is kept on purpose, because without it the old sibling would back up
an already-processed file as if it were the original. The fix for users is to update both plugins
together, which the changelog upgrade note says.
**Alternatives considered**:
- Migrate immediately whatever the sibling version: the old sibling would see an empty list and
  back up processed files over migrated flat originals.
- Refuse to run with an old sibling: that breaks the "every version combination" constraint.

**Rationale**: The constraint requires every combination to keep working. This keeps the old
sibling's view consistent until it is upgraded, with three small branches.
**Reversible**: Yes.

### Decision: Migration triggered by the presence of the legacy option

**Choice**: `Backup::maybe_migrate()` is hooked in `*_Plugin::admin_init` and skipped when
`wp_doing_ajax()`. It runs when the legacy option exists and `! sibling_is_legacy()`:
1. `claim( 'iloveimg_backup_migration_lock' )`, with a 300 s staleness window. If it fails,
   return.
2. `update_meta_cache( 'post', $ids )`. For each legacy ID with no record: if the post is an
   attachment with an attached file, and `BACKUP_FOLDER . wp_basename( file )` exists, write the
   record with the flat basename. Otherwise `error_log` "legacy backup missing for #ID" and skip.
3. Copy the raw option into `iloveimg_images_to_restore_legacy` (`update_option`, autoload false).
4. Run `delete_option( 'iloveimg_images_to_restore' )` and release the claim.

There is no separate schema flag. The presence of the legacy option **is** the flag, so the
migration also heals itself if the legacy option reappears after a rollback, or after an old
sibling is re-activated and then upgraded. Either plugin can run it, and it is idempotent: IDs that
already have a record are skipped. On multisite it runs per blog when that blog's dashboard is
loaded, so network activation does not matter.
**Alternatives considered**:
- An `iloveimg_backup_schema` DB flag: stops re-migrating legacy entries written after a
  rollback.
- The activation hook: does not run on update.
- A write-back of all records to the legacy option before deleting it: new nested paths are
  unreadable by old code anyway, so it adds nothing over the copy.

**Rationale**: A one-time, cheap and idempotent routine that follows the codebase's `admin_init`
pattern.
**Reversible**: Partial. Rollback means reinstalling the previous versions and then running
`wp option update iloveimg_images_to_restore "$(wp option get iloveimg_images_to_restore_legacy)"`.
That restores Restore for pre-upgrade items. Items backed up after the upgrade remain on disk under
`iloveimg-backup/<subdir>/`, with the path in `iloveimg_backup`, and can be recovered manually.
Document this in the CHANGELOG.

### Decision: Single-restore endpoint hardening

**Choice**: Keep the nonce check, but `render_button_restore()` now emits a nonce for the plugin's
existing item action (`iloveimg_watermark_nonce` / `iloveimg_compress_nonce`), and the handler
verifies that action. Add `current_user_can( 'upload_files' )`, `absint( $_POST['id'] )` and
`current_user_can( 'edit_post', $id )`. This mirrors `ilove_img_wm_library`. No JS change is
needed, because the JS forwards the hidden input value.
**Alternatives considered**: A capability check only, keeping the action-less nonce. That leaves
any action-less `-1` nonce valid for a destructive endpoint.
**Rationale**: Matches the per-item endpoints. The only cost is that open pages from before the
deploy need a refresh, and the existing error message already says so.
**Reversible**: Yes.

### Decision: Out of scope (explicitly not changed here)

- The WM queue lock's `add_option` non-atomicity.
- CP writing status 3 over an in-flight status 1.
- The cross-plugin in-flight checks that only look at status 1.
- Concurrency limits.

Backup correctness no longer depends on any of these, because the `ensure_backup()` ordering
protects it. They are tracked as follow-ups under Open Questions.

## Data Flow

### Backup creation under concurrency (auto-watermark and auto-compress on the same upload)

```
 upload ─► wp_generate_attachment_metadata
             ├─ WM process_attachment (prio 10): has_backup? no → async WM job
             └─ CP process_attachment (prio 11): has_backup? no → async CP job

 WM job (admin-ajax)                     DB / disk                          CP job (admin-ajax)
 ───────────────────                     ─────────                          ───────────────────
 status_watermark=1                                                         status_compress=1
 ensure_backup(id)                                                          ensure_backup(id)
  ├ record? no                                                               ├ record? no
  ├ processed? no                                                            ├ processed? no
  ├ INSERT IGNORE lock_{id} ──────────► 1 row  (WINNER)                      │
  │                                     lock_{id} exists ◄──── INSERT IGNORE ┤ 0 rows (LOSER)
  ├ copy attached → backup/2024/05/a.jpg                                     ├ sleep 250ms
  ├ size check ok                                                            ├ record? (fresh read)
  ├ update_post_meta(iloveimg_backup) ─► record written                      │
  ├ delete_option(lock_{id}) ─────────► lock gone                            ├ record? yes → 'exists'
  └ 'created'                                                                │
 mark_processed(id) ──────────────────► iloveimg_processed=1 ◄────────────── mark_processed(id)
 watermark sizes (API) ─► file modified                                      compress sizes (API)
```

Neither job modifies the file before the record exists. A loser that times out (10 s) aborts with
`backup_busy`: status 0, file untouched.

### Single restore

```
 JS restoreFile ─► ilove_img_*_restore
    nonce(action) → upload_files → id → edit_post
    Backup::restore(id)
      get_backup_path ─ null? ─► 404 (no mutation)
      in-flight (status=1 fresh)? ─► 409
      copy backup → attached ; md5 equal? ─ no ─► 500 (record + backup kept)
      regenerate_attachment_data
         └─ fires process_attachment (WM, CP): has_backup(id) = true → NO auto-dispatch
      ─ fail ─► 500 (record + backup kept, retry safe)
      delete status/result metas + iloveimg_processed
      wp_delete_file(backup)  (log if it survives)
      delete record (+ prune legacy id in compat mode)
    ◄─ 200 "File restored successfully."
```

### Restore all (resumable)

```
 JS: cursor=0, failed=[]
 loop:
   POST restore_all {nonce, cursor}
     manage_options + nonce
     ids = get_restorable_ids(cursor, 11)          // records ∪ legacy (compat), ASC
     for id in first 10: Backup::restore(id) → restored++ | failed[] += {id,msg}
     cursor = last processed id ; done = (count(ids) <= 10)
   ◄─ {done, cursor, restored, failed}
   failed.push(...)
 until done
 failed empty ? location.reload() : show "N images could not be restored" list
```

If the run is interrupted, the restored items no longer have records, so a new run continues with
the rest.

### Migration (admin_init, per blog)

```
 admin_init (not ajax)
   legacy option exists? ─ no ─► return
   sibling_is_legacy()?  ─ yes ─► return (compat mode continues)
   INSERT IGNORE iloveimg_backup_migration_lock ─ 0 rows ─► return
   for id in legacy ids:
      record exists? → skip
      attachment + attached file + backup/<basename> exists?
         yes → update_post_meta(id, iloveimg_backup, basename)
         no  → error_log, skip
   update_option(iloveimg_images_to_restore_legacy, raw, autoload=false)
   delete_option(iloveimg_images_to_restore)
   delete_option(migration lock)
```

### Mixed-version window (new WM, old CP active)

```
 new WM ensure_backup: creates record AND appends id to legacy list (racy RMW, advisory only)
 old CP: reads legacy list → sees id → no second backup; its Restore uses flat path (legacy entries)
         → for new nested backups its Restore is a silent no-op (accepted limitation, see compat decision)
 new WM readers: record first, then legacy fallback (basename)
 when CP is upgraded → next admin_init migrates the remaining legacy entries, deletes the option
```

## Contracts

Shared data contract between the two plugins (both plugins read and write it):

| Name | Kind | Declared in | Consumed by |
|------|------|-------------|-------------|
| `iloveimg_backup` (post meta, string: path relative to `iloveimg-backup/`) | type | `iloveimg-wp-watermark/admin/Ilove_Img_Wm_Backup.php`, `iloveimg-wp-compress/admin/Ilove_Img_Compress_Backup.php` | both `*_Backup`, both manual probes |
| `iloveimg_processed` (post meta, int 1) | type | same as above | both `*_Backup::is_processed()` |
| `iloveimg_backup_lock_{id}` (option, unix time, autoload no) | type | same as above | both `*_Backup::ensure_backup()`, `clear_all()` |
| `iloveimg_backup_migration_lock` (option) | type | same as above | both `*_Backup::maybe_migrate()` |
| `iloveimg_images_to_restore_legacy` (option, raw legacy JSON, autoload no) | type | same as above | rollback procedure, `clear_all()` |
| `ILOVE_IMG_WM_BACKUP_SCHEMA` (const = 2) | type | `iloveimg-wp-watermark/ilove-img-watermark.php` | `iloveimg-wp-compress/admin/Ilove_Img_Compress_Backup.php` |
| `ILOVE_IMG_COMPRESS_BACKUP_SCHEMA` (const = 2) | type | `iloveimg-wp-compress/ilove-img-compress.php` | `iloveimg-wp-watermark/admin/Ilove_Img_Wm_Backup.php` |

Per-plugin class API (each plugin declares its own copy; signatures identical):

| Name | Kind | Declared in | Consumed by |
|------|------|-------------|-------------|
| `Backup::is_enabled(): bool` | func | `iloveimg-wp-watermark/admin/Ilove_Img_Wm_Backup.php` / `iloveimg-wp-compress/admin/Ilove_Img_Compress_Backup.php` | `*_Backup::ensure_backup()`, `*_Resources::render_button_restore()` |
| `Backup::ensure_backup( int $id ): string\|\WP_Error` (`created`/`exists`/`skipped_processed`/`disabled`) | func | same | `iloveimg-wp-watermark/admin/Ilove_Img_Wm_Process.php`, `iloveimg-wp-compress/admin/Ilove_Img_Compress_Process.php` |
| `Backup::mark_processed( int $id ): void` | func | same | both `*_Process.php` |
| `Backup::is_processed( int $id ): bool` | func | same | `*_Backup` |
| `Backup::has_backup( int $id ): bool` (record or legacy entry) | func | same | both `*_Plugin::process_attachment()` |
| `Backup::get_backup_path( int $id ): ?string` (absolute, contained, exists) | func | same | `*_Resources::render_button_restore()`, `*_Backup::restore()`, manual probes |
| `Backup::restore( int $id ): true\|\WP_Error` | func | same | `*_Plugin::ilove_img_restore()`, `*_Plugin::ilove_img_*restore_all()`, manual probes |
| `Backup::get_restorable_ids( int $after_id, int $limit ): int[]` | func | same | `*_Plugin` restore-all handler |
| `Backup::clear_all(): true\|\WP_Error` | func | same | `*_Plugin` clear-backup handler |
| `Backup::delete_for_attachment( int $id ): void` | func | same | `*_Plugin` delete hook |
| `Backup::maybe_migrate(): void` | func | same | `*_Plugin::admin_init()`, manual probes |
| `Resources::regenerate_attachment_data( int $id ): bool` (was void) | func | `iloveimg-wp-watermark/admin/Ilove_Img_Wm_Resources.php`, `iloveimg-wp-compress/admin/Ilove_Img_Compress_Resources.php` | `*_Backup::restore()` |
| `wp_ajax_ilove_img_wm_restore_all` / `wp_ajax_ilove_img_compress_restore_all` POST `{nonce, cursor}` → `{done, cursor, restored, failed[]}` | endpoint | `*_Plugin.php` | `dev/js/common/backup/restoreAllFiles.js` (each plugin) |
| `wp_ajax_ilove_img_wm_clear_backup` / `wp_ajax_ilove_img_compress_clear_backup` → JSON success/error | endpoint | `*_Plugin.php` | `dev/js/common/backup/clear.js` (each plugin) |
| `wp_ajax_ilove_img_wm_restore` / `wp_ajax_ilove_img_compress_restore` POST `{id, _wpnonce(action)}` | endpoint | `*_Plugin.php` | `dev/js/common/backup/restoreFile.js` (unchanged), `*_Resources::render_button_restore()` |

## File Changes

| File | Action | Description |
|------|--------|-------------|
| `iloveimg-wp-watermark/admin/Ilove_Img_Wm_Backup.php` | Create | Static backup contract: claim/release (`INSERT IGNORE`), `ensure_backup`, `mark_processed`/`is_processed`, `has_backup`, `get_backup_path` (+ path validation and containment), `restore`, `get_restorable_ids`, `clear_all`, `delete_for_attachment`, `maybe_migrate`, compat-mode legacy helpers, `is_enabled` |
| `iloveimg-wp-watermark/admin/Ilove_Img_Wm_Process.php` | Modify | Replace the backup block (lines ~166-180) with `ensure_backup()` (abort on `WP_Error`: status 0, delete started, return error) and `mark_processed()` before the size loop |
| `iloveimg-wp-watermark/admin/Ilove_Img_Wm_Plugin.php` | Modify | `admin_init`: call `maybe_migrate()`. `ilove_img_restore`: action nonce, `upload_files`, `edit_post`, delegate to `Backup::restore`. `ilove_img_wm_restore_all`: cursor batches and JSON. `ilove_img_wm_clear_backup`: `clear_all()` and JSON. `process_attachment`: guard via `has_backup()`. `cleanup_on_delete`: delegate to `delete_for_attachment()` |
| `iloveimg-wp-watermark/admin/Ilove_Img_Wm_Resources.php` | Modify | `render_button_restore`: gate on `get_backup_path()` (no toggle), emit the `iloveimg_watermark_nonce` value, show the "Original not available" note. `regenerate_attachment_data`: return `bool` |
| `iloveimg-wp-watermark/admin/views/watermark.php` | Modify | Enable "Restore All"/"Clear backup" when `get_size_backup()` > 0, whatever the toggle (lines ~501, ~505) |
| `iloveimg-wp-watermark/ilove-img-watermark.php` | Modify | `define( 'ILOVE_IMG_WM_BACKUP_SCHEMA', 2 )` |
| `iloveimg-wp-watermark/dev/js/common/backup/restoreAllFiles.js` | Modify | Cursor loop until `done`, aggregate `failed`, show errors or reload |
| `iloveimg-wp-watermark/dev/js/common/backup/clear.js` | Modify | Show the server error message on failure |
| `iloveimg-wp-watermark/assets/js/main.min.js` | Modify | Rebuilt with `npm run build` (committed build output in WM) |
| `iloveimg-wp-watermark/tests/manual/verify-backup-registry.php` | Create | No-API probe: claim concurrency, byte-identical round trip, same basename, missing backup, legacy migration, path traversal rejection |
| `iloveimg-wp-watermark/tests/manual/verify-image-refresh.php` | Modify | `ilove_img_wm_refresh_has_backup()` reads the record via `Ilove_Img_Wm_Backup::get_backup_path()` instead of the legacy option. Add an sha1 compare of the original against the restored file |
| `iloveimg-wp-watermark/CHANGELOG.md` | Modify | `[Unreleased]` entry: backup registry fix, restore hardening, coordinated-release note, rollback procedure |
| `iloveimg-wp-compress/admin/Ilove_Img_Compress_Backup.php` | Create | Mirror of `Ilove_Img_Wm_Backup` (namespace `Ilove_Img_Compress`, `ILOVE_IMG_COMPRESS_*` constants, text domain `iloveimg`, sibling constant `ILOVE_IMG_WM_BACKUP_SCHEMA`) |
| `iloveimg-wp-compress/admin/Ilove_Img_Compress_Process.php` | Modify | Replace the backup block (lines ~92-105) with `ensure_backup()` (abort on `WP_Error`: status 0, delete started, return error) and `mark_processed()` |
| `iloveimg-wp-compress/admin/Ilove_Img_Compress_Plugin.php` | Modify | Same endpoint, guard and migration changes as WM. `delete_attachment` registered with `add_action`. `before_delete_attachment` delegates to `delete_for_attachment()` |
| `iloveimg-wp-compress/admin/Ilove_Img_Compress_Resources.php` | Modify | `render_button_restore` (gate, `iloveimg_compress_nonce`, note). `regenerate_attachment_data` returns `bool` |
| `iloveimg-wp-compress/admin/views/compress.php` | Modify | Enable "Restore All"/"Clear backup" when `get_size_backup()` > 0 (lines ~157, ~159) |
| `iloveimg-wp-compress/ilove-img-compress.php` | Modify | `define( 'ILOVE_IMG_COMPRESS_BACKUP_SCHEMA', 2 )` |
| `iloveimg-wp-compress/dev/js/common/backup/restoreAllFiles.js` | Modify | Cursor loop, as in WM |
| `iloveimg-wp-compress/dev/js/common/backup/clear.js` | Modify | Error display, as in WM |
| `iloveimg-wp-compress/tests/manual/verify-backup-registry.php` | Create | Mirror probe. Also runs the cross-plugin claim case (WM and CP `ensure_backup` on the same ID) when WM is active |
| `iloveimg-wp-compress/tests/manual/verify-image-refresh.php` | Modify | Replace the `pre_option_iloveimg_images_to_restore` fakes (lines ~268-276, ~352) with seeding/removing the `iloveimg_backup` record |
| `iloveimg-wp-compress/readme.txt` | Modify | Changelog entry (CP has no `CHANGELOG.md`; see Open Questions) |

CP `assets/js/main.min.js` is git-ignored build output. It is rebuilt with `npm run build` but not
committed.

## New Modules

None

## Test Strategy

No PHPUnit or Jest exists. The verification is the manual `wp eval-file` probes plus the CI gates.

| Component | Test type | Key scenarios | Notes |
|-----------|-----------|---------------|-------|
| `*_Backup::ensure_backup` claim | manual probe (concurrency) | `seq 10 \| xargs -P10 -I{} wp eval-file .../verify-backup-registry.php claim <id>` gives exactly 1 `created` and the others `exists`; 1 record; 1 file; sha1 = pre-run sha1; no `iloveimg_backup_lock_*` rows left | Run in both plugins. The CP probe also runs the WM and CP classes in parallel against the same ID |
| Stale claim | manual probe | Seed `iloveimg_backup_lock_<id>` with time() - 120 → `ensure_backup` reclaims and returns `created`; with time() → returns `backup_busy` after 10 s | No API |
| Processed marker | manual probe | Set `iloveimg_processed` with no record → `skipped_processed`, no file. Legacy `iloveimg_watermark` meta only → `skipped_processed` | |
| Byte-identical restore | manual probe | sha1(original) → `ensure_backup` + `mark_processed` → modify the file with `wp_get_image_editor()->rotate()->save()` → real AJAX restore handler (json neutralised) → sha1 equal; record, marker and status metas gone; backup file gone | No API quota |
| Same basename | manual probe | `samebase <id1> <id2>` (same name in different `YYYY/MM`) → two distinct backup paths; each restore returns its own sha1 | IDs supplied by the tester |
| Missing backup | manual probe | Delete the backup file → restore returns 404, status metas and record unchanged | |
| Path safety | manual probe | Records `../../wp-config.php`, `/etc/passwd`, `a/../../x`, a symlink out of the folder → `get_backup_path()` returns null; restore returns 404 | |
| In-flight guard | manual probe | `iloveimg_status_compress=1` with a fresh started time → restore returns 409, nothing mutated | |
| Restore all | manual probe and QA | 25 records → the JS loop makes 3 requests; interrupt after the 1st and re-run → completes; no auto re-dispatch (no `iloveimg_*_autodispatch_*` transients set and statuses not 1/3 afterwards) | |
| Migration | manual probe | Seed the legacy option (both JSON encodings: `JSON_FORCE_OBJECT` and plain) and flat files → `maybe_migrate()` → records = basenames, `_legacy` copy present, legacy option gone; run again → no-op; with the sibling constant missing but the sibling's folder constant defined → no-op | Simulate the sibling state by defining constants in the probe process |
| Endpoint auth | manual (QA) | Restore as a user without `edit_post` on the attachment → 403; wrong or `-1` nonce → 401 | |
| End to end | QA (real API) | 10 simultaneous uploads with auto-WM, auto-CP and backup on → every image has Restore; Restore all restores all of them byte-identical (spot-check sha1); WM → CP → re-WM → Restore returns the pre-first-touch bytes | Proposal success criteria |
| Mixed versions | QA | New WM with the old CP 3.0.0 active: process images, legacy list still receives IDs, old CP Restore works for legacy items; upgrade CP → migration runs on the next admin page | Release-gate check |
| Static gates | CI | phpstan level 5 and phpcs WPCS pass in both plugins (`$wpdb` raw queries use `prepare()` with targeted `phpcs:ignore` like the existing queries) | `.github/workflows/quality.yml` |

## Open Questions

1. **`-scaled` / `original_image`**: does `regenerate_attachment_data()` on a restored `-scaled`
   file drop `original_image` from the metadata? This is pre-existing behavior and does not block
   this design. If it is confirmed, the follow-up is to carry `original_image` over from the old
   metadata in `regenerate_attachment_data()`.
2. **Orphaned originals from past races**: flat backup files whose ID was lost from the legacy list
   may still be true originals. The migration does not adopt them, because ownership cannot be
   proven when basenames collide. Should a manual "adopt orphan backups" tool be scoped separately?
3. **CP changelog**: CP has no `CHANGELOG.md`, only the `readme.txt` `== Changelog ==` section. This
   design uses `readme.txt`. Confirm, or create a Keep-a-Changelog `CHANGELOG.md` in CP.
4. **PHP floor**: the proposal says PHP 7.4–8.4, but both plugin headers and `readme.txt` say
   `Requires PHP: 8.3`. The implementation should avoid 8.0+-only APIs (`str_starts_with`, `match`,
   nullsafe) unless 8.3 is confirmed as the real floor.
5. **An old sibling installed but inactive, activated after the migration**: it would not see
   migrated IDs, and could back up a processed file over a migrated flat original. Accepted as low
   risk and documented in both changelogs ("update both plugins together"). Confirm that this is
   acceptable.
6. **Follow-ups (out of scope, found during design)**:
   - the WM queue lock uses non-atomic `add_option` (switch to `INSERT IGNORE`);
   - CP writes status 3 over an in-flight status 1;
   - the `delete_attachment` cleanup is registered only in `admin_init`, so REST and CLI deletes
     leave orphan backups (handled safely by `wp_unique_filename()`, but they still use disk).
