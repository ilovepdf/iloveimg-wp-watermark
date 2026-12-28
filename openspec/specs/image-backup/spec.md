# Image Backup and Restore Specification

## Purpose

This spec defines how the plugins keep the original of every attachment they modify, and how
**Restore**, **Restore all** and **Clear backup** bring those originals back or discard them.

It applies to both `iloveimg-wp-watermark` and `iloveimg-wp-compress`. They share one backup folder
and one backup record per attachment, so the same requirements bind both plugins. A sibling change
with the same name in `iloveimg-wp-compress` MUST implement this spec identically.

"Original" means the attached file as it was before either plugin first modified it. "Processed"
means that either plugin has modified the attached file at least once since the last Restore.

## Requirements

### Requirement: Original backed up before the first modification

When backup is enabled, the system MUST store a copy of the original attached file before either
plugin modifies that file for the first time. A plugin MUST NOT modify the attached file until a
backup record exists for the attachment, except when the backup is skipped by the rules below.

#### Scenario: First processing creates the backup

- GIVEN backup is enabled
- AND an attachment that has never been processed and has no backup
- WHEN either plugin processes the attachment
- THEN a byte-identical copy of the attached file is stored in the backup folder
- AND a backup record pointing at that copy is attached to the attachment
- AND only after that is the attached file modified

#### Scenario: Concurrent jobs on the same attachment

- GIVEN backup is enabled
- AND an attachment with no backup
- WHEN Watermark and Compress (or two jobs of one plugin) start processing it at the same time
- THEN exactly one backup copy is created, and it is byte-identical to the original
- AND no job modifies the file before that backup record exists
- AND a job that cannot confirm the backup within its wait limit aborts without modifying the file
  and reports an error

#### Scenario: Concurrent jobs on different attachments

- GIVEN backup is enabled
- WHEN 10 different attachments are processed concurrently, in any mix of both plugins
- THEN each of the 10 attachments ends with its own backup record and backup file
- AND no backup record is lost

#### Scenario: Backup disabled

- GIVEN backup is disabled in both plugins
- WHEN an attachment is processed
- THEN no backup is created
- AND the processing still runs

### Requirement: An existing backup is never replaced

Once an attachment has a backup, the system MUST NOT overwrite, replace or re-create it while the
attachment remains processed. Reprocessing (single, bulk, auto, or by the other plugin) MUST keep
the existing backup.

#### Scenario: Reprocessing keeps the original backup

- GIVEN an attachment that was watermarked with a backup of its original
- WHEN it is compressed, watermarked again, or bulk-processed
- THEN the backup still holds the bytes of the original
- AND Restore returns those original bytes

### Requirement: A processed file is never stored as the original

The system MUST keep a persistent "processed" marker per attachment that only a successful Restore
clears. Metadata regeneration, image edits and status resets MUST NOT clear it. When a processed
attachment has no backup, the system MUST NOT create one from the current, already-processed file.

#### Scenario: Processed attachment without a backup

- GIVEN an attachment that is processed and has no backup (for example, it was processed while
  backup was disabled, or its backups were cleared)
- WHEN either plugin processes it again with backup enabled
- THEN no backup is created
- AND no Restore button is shown for it
- AND the attachment's detail view states that no original is available to restore

#### Scenario: Metadata regeneration does not reset the marker

- GIVEN a processed attachment
- WHEN its metadata is regenerated (thumbnail regeneration, image edit, or similar)
- THEN the attachment is still considered processed

### Requirement: Collision-free backup storage

Each backup file MUST be stored at a path unique to its attachment. Attachments with the same file
name in different upload folders MUST have separate backups. A backup MUST NOT overwrite another
attachment's backup.

#### Scenario: Same file name in different months

- GIVEN `2024/11/photo.jpg` and `2024/12/photo.jpg` are two different attachments
- WHEN both are processed with backup enabled
- THEN each has its own backup file
- AND restoring each one returns its own original bytes

### Requirement: Restore button visibility

The Restore button MUST be shown for an attachment if, and only if, that attachment has a backup
whose file exists. Button visibility MUST NOT depend on whether backup is currently enabled for new
images.

#### Scenario: Backup exists

- GIVEN an attachment with a valid backup
- WHEN its row or detail view is rendered (page load, or an AJAX fragment after processing)
- THEN the Restore button is shown

#### Scenario: Backup turned off after processing

- GIVEN an attachment with a valid backup
- WHEN the user turns backup off in settings
- THEN the Restore button is still shown for that attachment
- AND Restore all and Clear backup remain available while any backup exists

### Requirement: Verified Restore

Restore MUST replace the attached file with the backup bytes and verify that the result is
byte-identical to the backup. It MUST then regenerate the attachment sizes and clear both plugins'
status, result and processed metadata. The backup file and record MUST be removed only after all of
these steps succeed. On any failure, Restore MUST return an error and leave the backup file, the
backup record and the processed marker intact, so it can be retried.

#### Scenario: Successful restore

- GIVEN an attachment processed by Watermark and Compress, with a backup
- WHEN the user clicks Restore
- THEN the attached file is byte-identical to the original before the first processing
- AND the attachment's sizes are regenerated from it
- AND both plugins show the attachment as not processed
- AND its backup file and record no longer exist

#### Scenario: Backup file missing

- GIVEN an attachment whose backup record exists but whose backup file is missing
- WHEN Restore is requested
- THEN an error explaining that the backup is missing is returned
- AND no file, status or metadata is changed

#### Scenario: Copy fails

- GIVEN the attached file cannot be written
- WHEN Restore is requested
- THEN an error is returned
- AND the backup file, the backup record and the processed marker remain

#### Scenario: Attachment being processed

- GIVEN either plugin is currently processing the attachment
- WHEN Restore is requested
- THEN the request is refused with a "busy" error
- AND nothing is changed

#### Scenario: Restore does not trigger auto-processing

- GIVEN auto-watermark and/or auto-compress are enabled
- WHEN an attachment is restored (singly or via Restore all)
- THEN neither plugin starts processing the restored attachment

### Requirement: Restore endpoint authorization

The single Restore request MUST verify a nonce bound to the restore action. It MUST also require
the `upload_files` capability and `edit_post` on the requested attachment. Restore all and Clear
backup MUST keep requiring `manage_options` and their existing nonce.

#### Scenario: User without permission on the attachment

- GIVEN a logged-in user without `edit_post` on the attachment
- WHEN they send a Restore request for it, even with a valid nonce
- THEN the request is rejected with a permission error
- AND nothing is changed

#### Scenario: Invalid nonce

- GIVEN a Restore request with a missing, wrong or action-less nonce
- WHEN it is received
- THEN it is rejected
- AND nothing is changed

### Requirement: Backup paths cannot escape the backup folder

Every backup path read from storage MUST resolve to an existing file inside the backup folder.
Paths with `..` segments, absolute paths, and symlinks that point outside the folder MUST be
treated as "no backup".

#### Scenario: Tampered record

- GIVEN a backup record whose value is `../../wp-config.php`, an absolute path, or a symlink that
  resolves outside the backup folder
- WHEN its backup is resolved for display or Restore
- THEN it is treated as no backup
- AND no file outside the backup folder is read or written

### Requirement: Restore all covers every backup and is resumable

Restore all MUST restore every attachment that has a backup, including those listed only in the
legacy list during compatibility mode. It MUST process them in bounded batches and report failures
per attachment. If it is interrupted, running it again MUST continue with the attachments that
still have a backup.

#### Scenario: All backed-up attachments restored

- GIVEN 25 attachments with backups
- WHEN the user runs Restore all
- THEN all 25 are restored with byte-identical originals
- AND the UI reports completion

#### Scenario: Partial failure

- GIVEN one of the attachments has a missing backup file
- WHEN Restore all runs
- THEN the others are restored
- AND the failing attachment is reported with its error and keeps its backup record

#### Scenario: Interrupted run

- GIVEN Restore all was interrupted after some batches
- WHEN the user runs it again
- THEN the remaining attachments with backups are restored
- AND no backup is orphaned by the interruption

### Requirement: Clear backup

Clear backup MUST delete all backup files and records of both plugins. It MUST report failure if
any part cannot be deleted. It MUST keep the processed markers, so cleared attachments are not later
backed up from their processed files.

#### Scenario: Clear then reprocess

- GIVEN processed attachments with backups
- WHEN the user runs Clear backup and then reprocesses one of them
- THEN no new backup is created for it
- AND no Restore button is shown for it

### Requirement: Attachment deletion removes its backup

When an attachment is permanently deleted, its backup file, backup record and claim data MUST be
removed. No other attachment's backup may be touched.

#### Scenario: Delete one of two same-name attachments

- GIVEN two attachments named `photo.jpg` in different months, both with backups
- WHEN one of them is deleted
- THEN only its backup is removed
- AND the other one still restores its own original

### Requirement: Migration from the legacy registry

On upgrade, the system MUST convert every attachment ID in the legacy option
`iloveimg_images_to_restore` into a per-attachment backup record pointing at its existing flat
backup file, when that file exists. Migration MUST be idempotent and safe if both plugins trigger
it. It MUST keep a copy of the legacy value for rollback, and it MUST NOT run while an older version
of the sibling plugin is active.

#### Scenario: Upgrade with existing backups

- GIVEN the legacy option lists 5 IDs and their flat backup files exist
- WHEN an admin page loads after both plugins are upgraded
- THEN each of the 5 attachments has a backup record and shows the Restore button
- AND Restore returns the bytes of its flat backup file
- AND the legacy value is preserved under `iloveimg_images_to_restore_legacy`

#### Scenario: Migration triggered twice

- GIVEN both plugins run the migration in overlapping requests
- WHEN both finish
- THEN each attachment has exactly one backup record
- AND no backup file is duplicated or lost

#### Scenario: Legacy ID with missing file

- GIVEN a legacy ID whose flat backup file does not exist
- WHEN migration runs
- THEN no record is created for it
- AND the attachment shows no Restore button

### Requirement: Compatibility with an older sibling plugin

While the sibling plugin is active at a version that still uses the legacy registry, the upgraded
plugin MUST also read the legacy list when deciding whether a backup exists, and MUST also add new
backups to it. This keeps both plugins from backing up an already-backed-up attachment again.

#### Scenario: Watermark upgraded, Compress not

- GIVEN Watermark is on the new version and Compress is on an older version, both active
- WHEN an image is watermarked and then compressed
- THEN the original backup is kept
- AND Restore from the upgraded plugin returns the original bytes
- AND Restore from the older plugin is not guaranteed for backups created after the upgrade
  (accepted limitation: they live under `iloveimg-backup/<subdir>/`, which the older plugin cannot
  read). The original stays available until the older plugin is upgraded too.
