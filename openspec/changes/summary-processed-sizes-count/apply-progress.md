# Apply Progress: summary-processed-sizes-count

## Batch 1 — 2026-12-30

Tasks were run sequentially by one worker (2.1/2.2/3.1/4.1 depend on 1.1 and on each other's output; sdd-batch.js grouping overridden).

### Completed
- [1.1] Size outcome constants, `get_size_outcome()`, `get_sizes_summary()`; `get_sizes_watermarked()` returns applied count
- [2.1] Reworked `render_watermark_details()` (X of Y, skipped/failed span, per-row reasons)
- [2.2] Per-size outcome writer, `apply_watermark_to_file()`, per-size failure handling, 0-applied job outcome
- [3.1] `tests/manual/verify-size-summary.php` (not executed)

### Files changed
- admin/Ilove_Img_Wm_Resources.php (modified)
- admin/Ilove_Img_Wm_Process.php (modified)
- tests/manual/verify-size-summary.php (created)
- CHANGELOG.md (modified)

### Deviations
- 2.2: added private `build_size_entry()` (entry built in 6 places; keeps `watermarked` = 1/null in one spot).
- 4.1: ran `node .github/scripts/make-pot.mjs` directly instead of `npm run i18n:pot` to avoid rebuilding tracked assets.

### Issues
- 4.1: PARTIAL — `languages/iloveimg-watermark.pot` not regenerated: make-pot needs mbstring (system PHP lacks it; Local's PHP binary missing libtidy). CHANGELOG entry added.
- orchestrator: WP-CLI probes (new probe, verify-bulk-skip.php, verify-backup-registry.php) not executed — no usable WP-CLI/DB here; run from the Local site shell. phpstan + phpcs clean on changed files.
- orchestrator: 0-applied jobs still run `mark_processed()` (backup marker) before the loop, as before this change; skip gate uses applied count so retry remains possible.

---

## Batch 2 — 2026-12-30 (verify round 1 fixes)

### Completed
- [5.1] Shared-file dedup (`$processed_paths`, `SIZE_REASON_SHARED_FILE`, label)
- [5.2] `Ilove_Img_Wm_Backup::unmark_processed()`; marker rollback on 0-applied branch and outer catch when `! $was_processed && ! $file_written`
- [5.3] Probe groups (g) shared file and (h) marker (offline: bogus keys + closed local port; not executed)
- R1-SEC2: thickbox `title` uses `esc_attr`

### Files changed
- admin/Ilove_Img_Wm_Process.php, admin/Ilove_Img_Wm_Resources.php, admin/Ilove_Img_Wm_Backup.php (modified)
- tests/manual/verify-size-summary.php, CHANGELOG.md (modified)

### Deviations
- 5.2: `$file_written` passed by reference to `apply_watermark_to_file()`; private `rollback_processed_marker()` helper; `$was_processed` defaults to true so an early error never removes a marker this job didn't set.

### Issues
- orchestrator: probe still not executed (no WP-CLI/DB); the "file written → marker kept" path has no offline check.

---

## Batch 3 — 2026-12-30 (verify round 2 fixes)

### Completed
- [6.1] Probe size filter now includes alias sizes; header comment no longer claims "no API call"
- [6.2] Marker rollback runs before the status reset on both error exits; residual race documented in comments

### Files changed
- tests/manual/verify-size-summary.php, admin/Ilove_Img_Wm_Process.php (modified)

### Deviations
None

### Issues
- orchestrator: probe still not executed (no WP-CLI/DB).
