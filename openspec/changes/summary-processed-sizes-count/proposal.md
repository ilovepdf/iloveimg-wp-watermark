# Proposal: Per-image size summary matches the detail and reports skipped/failed sizes

## Intent

After watermarking an image, the summary ("Watermark applied to N sizes") and the per-size detail can be read as disagreeing, and the user is never told which sizes were skipped or failed, or why. Reported case: summary "5 sizes", detail shows the watermark applied to 3.

Root causes (see `exploration.md`):
- The summary counts `isset()` while the detail uses truthiness, so a stored `0`/`false` is counted but shown "Not applied".
- The detail lists every size, including never-attempted ones, as "Not applied" with no reason, so the row count is easy to read as "processed".
- Sizes with no URL are dropped silently; one API failure aborts the whole job and discards the record of the sizes already watermarked.

## Scope

### In Scope
- One "applied" predicate shared by the summary count, the detail rows and the "already watermarked" skip gate.
- A per-size outcome recorded in the existing `iloveimg_watermark` meta: **applied**, **skipped** (reason: not selected in settings, source file missing/invalid) or **failed** (API/SDK error).
- Per-size failure handling: a failing size is marked failed and the job continues with the remaining sizes (user decision).
- Summary shows "applied X of Y sizes" where Y is the number of detail rows, plus the skipped and failed counts when non-zero; each detail row shows its outcome and reason.
- Backward-compatible reading of meta written by previous versions (`null` / `1` / `0` / `false`).
- Manual WP-CLI probe in `tests/manual/` covering the scenarios; CHANGELOG `[Unreleased]` entry.

### Out of Scope
- A "too small" skip rule (user decision: not added).
- Retrying only the failed sizes of a partially watermarked image (restore + re-apply remains the path).
- Latent `initial`-key bugs in `get_saving()` / `get_files_sizes()` and the dead call in `show_media_info()`.
- Bulk/overview counters (they count images, not sizes).
- Adding PHPUnit (would be a new dev dependency; no test infrastructure today).

## Approach

Extend each per-size meta entry with an outcome (status + reason) while keeping the existing `watermarked` key, so old readers and the bulk-skip logic keep working. The writer records every size it considers (including sizes with no URL as skipped) and wraps each size's API call in its own try/catch, marking failures and continuing. Reading goes through one helper that derives the outcome for both new and legacy entries; the summary count, detail rows and skip gate all use it. The summary markup keeps the `iloveimg_sizes_watermarked` class that `dev/js/common/rowStatus.js` relies on.

Job outcome: if at least one size was applied, the job completes (status done) and the summary lists skipped/failed sizes. If no size was applied and at least one failed, the job reports an error naming the failed sizes and the image stays eligible for a new attempt.

## Constraints

- Mirror in `iloveimg-wp-compress` (sibling change `iloveimg-wp-compress/openspec/changes/summary-processed-sizes-count/`); keep the outcome vocabulary identical in both plugins.
- PHP 8.3/8.4, WordPress coding standards; phpstan + phpcs must pass.
- All output escaped; new strings translatable in the `iloveimg-watermark` text domain.
- Edit `dev/` sources only if JS changes; rebuild with `npm run build`.
- Existing `image-backup` behaviour (backup before first modification) must not change.

## Affected Areas

| Area / Module | Impact | Description |
|---------------|--------|-------------|
| `admin/` watermark process | Modified | Per-size outcome recording, per-size failure handling, job outcome |
| `admin/` resources (rendering/counters) | Modified | Shared predicate, summary text, detail reasons |
| `tests/manual` | New | Probe for summary/detail consistency |
| `CHANGELOG.md`, `languages/` | Modified | Changelog entry, new strings |

## Risks

| Risk | Likelihood | Mitigation |
|------|------------|------------|
| Predicate change alters the skip gate for legacy `0`/`false` rows (they become re-processable) | Low | Intended: those sizes were never watermarked; documented in CHANGELOG |
| Continuing after a failure consumes API credits for the remaining sizes | Med | Accepted by the user; same credits as a successful run |
| Partially watermarked image cannot retry only failed sizes | Med | Failed sizes are listed; restore from backup + re-apply |
| Legacy meta without outcome renders wrongly | Low | Derivation helper + probe scenarios for legacy shapes |

## Rollback Plan

Revert the branch commits. Meta written by the new version keeps the `watermarked` key with the same meaning (`1` applied, `null` not applied), so the previous version still reads it correctly; the extra keys are ignored.

## Dependencies

- None (no new packages).

## Success Criteria

- [ ] The summary's applied count always equals the number of detail rows marked applied, and its total equals the number of detail rows.
- [ ] Skipped and failed sizes are visible to the user with a reason.
- [ ] One failing size no longer discards the other sizes' results.
- [ ] phpstan and phpcs pass; the manual probe passes all scenarios.
