# Proposal: Reliable backups and Restore across Watermark and Compress

## Intent

QA reports that some processed images show no **Restore** button and are skipped by **Restore all**.
Reprocessing them with bulk brings the button back, but Restore then returns the already-processed
image instead of the original.

This is not browser caching. Both plugins keep the backup registry in one shared option,
`iloveimg_images_to_restore` (a JSON list of attachment IDs), and update it with a non-atomic
read-modify-write from concurrent requests:
- up to 3 parallel jobs per plugin;
- auto-watermark and auto-compress fire together on upload;
- Watermark releases its queue lock before the write, and Compress has no lock.

Each request also reads the option from WordPress's per-request `alloptions` snapshot, which widens
the window. When two writes collide, one ID is lost. That attachment then:
- has a backup file but no Restore button;
- is skipped by Restore all;
- gets a *new* backup on the next run. That backup is a copy of the processed file, and it
  overwrites the original backup because backups are keyed by basename only.

Other defects found:
- Same-basename files from different upload folders share one backup file.
- One plugin can back up a file the other plugin already processed.
- Restore copies without checking that the backup file exists.

Users must always be able to restore the true original of any image the plugins modified.

## Scope

### In Scope
- **Per-attachment backup record:** replace the shared list with post meta on each attachment. The
  meta key is shared by both plugins. It is written with an atomic create-once guard, so concurrent
  jobs can no longer lose or duplicate entries.
- **Create-once backup files:**
  - the backup path mirrors the uploads sub-directory, so it cannot collide;
  - an existing backup is never overwritten;
  - a file that is already processed (watermark or compress status says so) and has no backup is not
    backed up as if it were the original.
- **Readers switch to the new record:**
  - the Restore button;
  - single Restore and Restore all;
  - "Clear backup";
  - the auto-process-on-upload guard;
  - attachment-delete cleanup;
  - backup size and existence checks.
- **Safe restore:** if the backup file is missing, Restore fails with a clear error. It never
  silently "succeeds" or clears metadata. The backup file and record are deleted only after a
  verified copy.
- **Reliable "already processed" signal:** the status metas are reset to 0 on every
  `wp_generate_attachment_metadata` run, so they cannot drive the skip-backup rule. A persistent
  per-attachment marker that only Restore clears is needed.
- **Restore all must not re-trigger auto-processing:** today it deletes the registry inside its
  loop, so the regenerate hook can re-dispatch auto-watermark or auto-compress on restored images
  (inferred from code). It must also stay resumable if interrupted.
- **Single-restore endpoint hardening:** add the missing capability check (`edit_post` on the
  attachment, matching the per-item endpoints) to the restore handler in both plugins.
- **One-time migration:**
  - convert existing `iloveimg_images_to_restore` IDs into per-attachment records that point at the
    existing flat backup files;
  - keep legacy flat backups restorable;
  - make it idempotent and safe to run from either plugin.
- **Mirror in `iloveimg-wp-compress`:** both plugins share the folder and the state, so both ship the
  same contract. This change designs both. A sibling change with the same name,
  `backup-registry-race`, will be opened in `iloveimg-wp-compress/openspec/changes/` for its tasks
  and apply.

### Out of Scope
- Recovering originals that are already overwritten by processed copies. They are lost, and code
  cannot get them back.
- Browser or CDN caching and the versioned image URLs (handled by `ia209875-1562-image-cache-busting`).
- Backing up intermediate sizes. Restore keeps regenerating them from the restored full file, as
  today.
- Refactoring the two plugins into a shared library or package.
- Changing the per-plugin concurrency limits or queue design beyond what the backup write needs.
- **Reprocessing guard (sibling change):** blocking bulk, auto and manual runs from re-applying a
  watermark or compression to an attachment that already has it. This needs a per-plugin "done"
  check in `*_Process` and in the bulk filters, and a product decision (block vs. force). The
  existing `iloveimg_watermark` / `iloveimg_compress` metas can serve as that check.
- **Auto-watermark + auto-compress on the same upload (sibling change):** the second plugin finds
  the first one in flight, sets status 3 (queued), and nothing ever retries it, so only one is
  applied.

## Approach

1. **Record:** the attachment meta key stores the backup's path relative to the backup folder. The
   write must be guarded by a truly atomic create-once claim. Exploration showed that
   `add_post_meta( ..., true )` is **not** atomic: core runs SELECT COUNT and then INSERT, and
   postmeta has no UNIQUE key. `add_option` is not atomic either: core writes with
   `INSERT ... ON DUPLICATE KEY UPDATE`, so two racing requests can both "win". The design uses
   `INSERT IGNORE` on an options row, the same technique as core's `WP_Upgrader::create_lock()`.
   Either way, no shared read-modify-write of a global list remains.
2. **Backup creation:** one guarded routine, the same in each plugin:
   - if the record already exists, do nothing;
   - if the attachment is already processed by either plugin, do not back it up;
   - otherwise, copy the attached file to `iloveimg-backup/<uploads-subdir>/<basename>` without
     overwriting, then write the record.
3. **Restore:** resolve the record, verify the backup file, copy it back, regenerate the sizes, then
   clear the plugin status meta and the record. Restore all iterates over attachments that have the
   record (a meta query), not over the option.
4. **Migration:** a versioned one-time routine on `admin_init` in both plugins. It is guarded by a DB
   flag, so whichever plugin runs first does the work. Afterwards the legacy option is deleted.

The architect decides the exact meta key, the migration trigger and flag, and how much logic may be
identical across the two plugins.

## Constraints

- Follow the existing patterns in each plugin:
  - hook registration in `*_Plugin`;
  - static helpers in `*_Resources`;
  - processing in `*_Process`;
  - the `iloveimg_*` naming.
- The two plugins MUST stay compatible with each other in every version combination a site can have
  installed. Older versions of the other plugin may still read or write the legacy option during an
  upgrade window.
- Preserve every nonce and capability check on the restore, restore-all and clear-backup endpoints.
  Restore paths must never escape the backup folder (no `..`, no absolute paths taken from meta).
- No new runtime dependencies. Support PHP 7.4 through 8.4, and multisite (per-blog options and
  meta).
- No silent failures: copy or regeneration errors are surfaced, not swallowed.

## Affected Areas

| Area / Module | Impact | Description |
|---------------|--------|-------------|
| `iloveimg-wp-watermark/admin` (Process) | Modified | Guarded backup creation before watermarking |
| `iloveimg-wp-watermark/admin` (Plugin, Resources) | Modified | Restore, Restore all, clear backup, delete cleanup, Restore button, auto-upload guard, migration |
| `iloveimg-wp-compress/admin` (Process) | Modified | Same guarded backup creation before compressing |
| `iloveimg-wp-compress/admin` (Plugin, Resources) | Modified | Same readers and migration as Watermark |
| `tests/manual` probes (both plugins) | Modified | Concurrency and restore-original checks |

Mirroring in `iloveimg-wp-compress` is **required**. Sibling change:
`iloveimg-wp-compress/openspec/changes/backup-registry-race/` (to be created).

## Risks

| Risk | Likelihood | Mitigation |
|------|------------|------------|
| Mixed versions (one plugin upgraded, the other not) diverge on the registry | Med | The new code also honors legacy option entries until migration. Release both plugins together and note it in the CHANGELOG |
| The migration maps an ID to a flat backup that belongs to another same-basename file | Low | Accept the current behavior for legacy entries and document it. All new backups use collision-free paths |
| The "already processed, skip backup" rule leaves no Restore for files that were never backed up | Med | This is the correct behavior: no Restore is better than a Restore that brings back a processed file. Surface a "no original available" state |
| Backups on disk grow, because they are never overwritten | Low | Records and files are removed on restore, delete and Clear backup, the same as today |

## Rollback Plan

Revert the release in both plugins. Before deleting the legacy option, the migration writes it back
from the per-attachment records, or keeps a copy under `iloveimg_images_to_restore_legacy`. That
lets the previous versions keep restoring. The architect chooses which. Backup files stay where they
are: flat legacy files are not moved, and new nested files remain readable by path if needed.

## Dependencies

- Coordinated release of `iloveimg-wp-watermark` and `iloveimg-wp-compress`.

## Success Criteria

- [ ] Uploading 10 images at once, with auto-watermark, auto-compress and backup enabled, gives every
      processed image a Restore button, and Restore all covers all of them.
- [ ] After any sequence of watermark, compress and reprocess, Restore returns a byte-identical copy
      of the file as it was before the first plugin touched it.
- [ ] Two attachments with the same basename in different upload folders restore their own originals.
- [ ] Restore with a missing backup file returns an error and leaves the status meta intact.
- [ ] Existing sites keep a working Restore for all images listed in the legacy option after the
      upgrade.
- [ ] phpstan and phpcs pass in both plugins.
