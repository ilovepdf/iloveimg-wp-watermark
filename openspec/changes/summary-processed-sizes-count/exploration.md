# Exploration: summary-processed-sizes-count

Source: internal bug report (summary says "5 sizes processed", detail shows the watermark applied to only 3; skipped/failed sizes must be reported). Sibling change: `iloveimg-wp-compress/openspec/changes/summary-processed-sizes-count/`.

## Findings

- **Summary count** — `get_sizes_watermarked()` counts entries with `isset($image['watermarked'])` (`admin/Ilove_Img_Wm_Resources.php:286-301`); label "Watermark applied to %s sizes" (`:372-378`). Also used as the "already watermarked" skip gate (`admin/Ilove_Img_Wm_Process.php:117`).
- **Detail** — `render_watermark_details()` prints one row per stored size; "Applied" only when the value is truthy, "Not applied" otherwise, with no reason (`Resources.php:329-363`).
- **Conflict (verified at source)** — summary uses `isset()`, detail uses truthiness. A stored `0`/`false` is counted as applied but shown "Not applied". The current writer (and v2.3.1) only writes `null` or `1`, so with plugin-written data both agree; the reported 5-vs-3 is most likely the user reading all detail rows (incl. "Not applied") as processed, or legacy/foreign `0`/`false` values.
- **Writer** — `Process.php:208-246`: sizes with no URL are skipped before any entry (invisible); invalid source file → entry `null` (shown "Not applied", no reason); not in configured sizes → `null`; configured + success → `1`. Meta written once after the loop.
- **Failures** — any exception from `WatermarkImageTask` aborts the whole job (outer catch `Process.php:273-284`): status 0, no meta written, earlier sizes already watermarked on disk but unrecorded.
- **JS** — no client-side count; `dev/js/common/rowStatus.js:34-35` detects completion by the `iloveimg_sizes_watermarked` class (contract to preserve).
- **Latent** — `get_saving()` and `get_files_sizes()` read `initial`, never written (`Resources.php:160-172`, `:698-712`). Out of scope. Dead call at `Plugin.php:690`.
- **Tests** — none automated; `tests/manual/verify-bulk-skip.php` has `iloveimg_watermark` fixtures (pattern for a new probe).
- No "too small" skip rule exists.
