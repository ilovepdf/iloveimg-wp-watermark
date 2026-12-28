# Proposal: Bulk watermark skips already-watermarked images

## Intent

The native media-library bulk action "Watermark" applies the watermark again to images that already have it, which
leaves a double watermark. The single-row action cannot, but only because the UI hides its button: nothing on the
server refuses to watermark an image twice. The bulk action must skip already-watermarked images and process only the
rest. The menu option stays, because it is a native WordPress section.

The "watermarked copy saved as original, so restore keeps the mark" consequence from the report is a `master` bug,
already fixed by the base branch `fix/backup-registry-race` (backups are never taken of a processed file). This change
removes the remaining double watermark.

## Scope

### In Scope
- Server-side guard in the watermark job: an attachment that is already watermarked is not processed again, and an
  attachment with a fresh in-flight job does not get a second one. The guard sits before any status write, so it
  covers every entry point (bulk, "Watermark all", single button, auto-watermark loopback). It also stops the
  gate-busy branch from downgrading a finished row to status 3/0.
- An explicit "skipped (already watermarked)" response from the trigger AJAX action, distinguishable from success and
  failure, inside the existing HTML-fragment contract.
- Client bulk flow (`upload.php` and own submenu):
  - pre-filter rows already watermarked or in flight;
  - handle a selection that is empty after filtering (no fall-through to the `js_required` redirect);
  - count skipped items in the single summary notice;
  - leave no stuck spinners or disabled buttons.
- Manual WP-CLI probe in `tests/manual/` covering the server guard.

### Out of Scope
- An atomic per-attachment job lock and making the queue lock atomic. Separate change.
- Images first watermarked with backups disabled stay without an original. This is the accepted trade-off of the
  backup-registry design.
- Partially failed jobs (marker set, no result meta) are still retryable. No change.
- Deduplicating the completion code in `watermark/index.js` ("Watermark all"), the no-op own-page "Delete" bulk
  action, and the restore/job race.

## Approach

1. **One "already watermarked" predicate for skipping:** the `iloveimg_watermark` result meta is present.
   - It is plugin-specific. The shared `iloveimg_processed` marker / `Backup::is_processed()` is also true for
     images that are only compressed, so it would wrongly block watermarking.
   - It is deleted only by Restore.
   - It survives the status resets that make `iloveimg_status_watermark == 2` unreliable.
2. **Guard in `Ilove_Img_Wm_Process::watermark()`**, after MIME and size validation and before the queue gate and
   any status write:
   - already watermarked: return a skip result without touching files, status or backup;
   - fresh in flight: return without starting a job.
3. **AJAX trigger handler.** On skip, emit the existing done fragment plus a minimal, explicit skip marker. On in
   flight, keep emitting the `.iloveimg_watermarking` fragment so the poller attaches. Nonce and capability checks
   stay first and unchanged. The exact marker is decided in design and is shared with the compress sibling.
4. **Client.**
   - `dev/js/bulk/index.js` excludes rows showing the done marker (`a.iloveimg_sizes_watermarked`) or a disabled
     button. Ineligible and non-image rows are not treated as watermarked.
   - `queue.js` gains a `skipped` outcome for server-reported skips. The server stays authoritative.
   - The summary notice reports watermarked, skipped and failed counts.
5. Rebuild the bundle locally with `npm run build` for testing. The bundle is gitignored and CI builds it.

Mirrored in `iloveimg-wp-compress` → `openspec/changes/bulk-skip-processed/` (same approach, with `iloveimg_compress`
as the predicate). Keep both implementations aligned.

## Constraints

- Keep the AJAX guard order (nonce → `upload_files` → `edit_post`) and the HTTP contract the client relies on
  (202 while polling, HTML fragments, `a.iloveimg_sizes_watermarked` as the done contract).
- No new status values.
- No new dependencies. Follow existing patterns. Translatable strings use the plugin's text domain with translators
  comments.
- Behaviour must stay mirrored with the compress plugin.

## Affected Areas

| Area / Module | Impact | Description |
|---------------|--------|-------------|
| Watermark job (`admin` Process) | Modified | Early skip / in-flight guard before the gate and status writes |
| AJAX trigger handler (`admin` Plugin) | Modified | Skip response alongside done / in-progress / error |
| Bulk JS (`dev/js/bulk`) | Modified | Pre-filter, `skipped` outcome, empty-selection handling, summary counts |
| Manual tests (`tests/manual`) | New | WP-CLI probe for the guard |

## Risks

| Risk | Likelihood | Mitigation |
|------|------------|------------|
| An image edited in the WP image editor keeps the result meta and is not re-watermarked automatically | Med | Its pixels derive from the watermarked file, so re-watermarking would double the mark anyway. Restore clears the meta. Document in the spec. |
| Same-ID concurrent requests can still both start | Low | The in-flight check narrows the window. A full lock is deferred (out of scope). |
| Compress and watermark implementations drift | Med | Sibling changes with the same spec scenarios, reviewed together. |

## Rollback Plan

Revert the change's commits on `fix/bulk-skip-processed` in this repo (and the sibling repo, if reverting both). There
is no data migration and no new meta or option. The guard only reads existing meta, so reverting restores the
previous behaviour with no cleanup.

## Dependencies

- Base branch `fix/backup-registry-race` must land first, or together with this change.

## Success Criteria

- [ ] A bulk watermark on a mix of watermarked and clean images processes only the clean ones. The summary shows the
      watermarked and skipped counts.
- [ ] A bulk watermark on only-watermarked images sends no job, modifies no file, keeps the backup untouched and shows
      an info notice.
- [ ] A direct AJAX trigger for an already-watermarked ID does not call the API and does not change its status
      (server guard, verified by the probe).
- [ ] A selected in-flight image does not get a second job.
- [ ] Restore followed by watermark still works. The single action and "Watermark all" do not regress.
