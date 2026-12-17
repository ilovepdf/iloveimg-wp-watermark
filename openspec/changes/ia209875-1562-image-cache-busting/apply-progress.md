# Apply Progress: ia209875-1562-image-cache-busting

## Batch 1 — 2026-12-16

### Completed
- [1.1] `IMAGE_VERSION_ARG` + `get_upload_path_from_url()`
- [1.2] `get_file_version()` + `add_version_to_url()`
- [1.3] `render_image_urls()` (URL-map span)
- [1.4] `render_watermark_done_fragment()`
- [2.1] `resolve_source_path()` delegates to the shared helper; `resolve_overlay_path()` step 2 removed
- [2.2] `register_image_version_filters()` + three filter callbacks, called from `admin_init()`
- [2.3] Both AJAX done branches render `render_watermark_done_fragment()`
- [3.1] `refreshRowImages()` called from `applyFragment()`
- [3.2] Delegated, wrapper-qualified restore binding
- [5.1] CHANGELOG `[Unreleased]` → `### Fixed` entries

### Files changed
- admin/Ilove_Img_Wm_Resources.php (modified)
- admin/Ilove_Img_Wm_Process.php (modified)
- admin/Ilove_Img_Wm_Plugin.php (modified)
- dev/js/common/rowStatus.js (modified)
- dev/js/common/backup/restoreFile.js (modified)
- CHANGELOG.md (modified)

### Deviations
- 2.1: overlay step 1 now requires the uploads base URL as a prefix (previously matched anywhere in the string) and rejects `..`; URLs that only matched mid-string fall through to the unchanged `attachment_url_to_postid` fallback.
- 1.1: `get_upload_path_from_url()` also rejects NUL bytes, an empty relative part and backslash-separated `..` segments.
- 2.2: srcset and attachment-for-js filter inputs typed as `mixed` (other plugins may pass anything), to keep phpstan free of redundant-check findings.

### Issues
- orchestrator: `wp` CLI not installed; PHP helpers were checked with stubbed WP functions only. Real filters, srcset and media-grid output still need the manual probe and browser checklist.
- gate: phpcs clean on the 3 PHP files; phpstan 24 errors before and after, all in `tests/manual/*` (pre-existing). `npm run build` passes; no eslint config.

---

## Batch 2 — 2026-12-16

### Completed
- [4.1] Probe updated: version filters registered at start-up, per-size `ver` column, srcset check, done-fragment URL map + Restore button assertion, layer 2 fetches the versioned URL
- [4.2] Quality gates run

### Files changed
- tests/manual/verify-image-refresh.php (modified, untracked file)

### Deviations
- 4.1: the Restore button is asserted unconditionally after WATERMARK, because the probe already aborts when backup is off.

### Issues
- gate: `npm run build` passes. phpcs is clean on every file of this change; whole-repo `phpcs -s ./` fails only on the untracked `.claude/*.js` tooling (phpcs scans JS, ~10k errors) and the pre-existing `tests/manual/verify-watermark-size.php` (5 errors). Recommend excluding `.claude/` in the phpcs config (separate chore).
- gate: phpstan 25 errors (baseline 24), all in `tests/manual/*`. The 22 in `verify-image-refresh.php` are all `class.notFound` / `function.notFound` for `WP_CLI` (no WP-CLI stubs); +1 comes from one more `WP_CLI::` call. No findings in production code.
- orchestrator: worker reported PARTIAL only because the whole-repo commands exit non-zero on pre-existing, out-of-scope files; accepted as done.
- orchestrator: probe and browser checklist not run (real API quota / no wp CLI in this environment); left for the user.

---

## Batch 3 — 2026-12-16 (fix from the first probe run)

### Completed
- [6.1] `get_file_version()` returns `<mtime>-<size>`; the probe accepts `^\d+-\d+$`

### Files changed
- admin/Ilove_Img_Wm_Resources.php (modified)
- tests/manual/verify-image-refresh.php (modified)
- dev/js/common/rowStatus.js (comments only)

### Deviations
- 6.1: also updated two `iloveimg_v=<mtime>` comments in `rowStatus.js` so they stay accurate.

### Issues
- orchestrator: first user probe run (attachment 35, 1 iteration) gave 2 FAIL `ver unchanged` on `full` after RESTORE: the restore wrote within the same second as the watermark download. All other checks passed (watermark with versioned src, srcset, done-fragment map, Restore button). Re-run pending.

---

## Probe re-run — 2026-12-16

- orchestrator: user re-ran the probe (attachment 35, 1 iteration): 4 steps, **0 FAIL**, 12 WARN (layer-3 heuristic only). The same-second case happened again (`full` RESTORE #1 at the same mtime as WATERMARK #1, `…734-72225` → `…734-56789`) and the size component changed the version. Disk, HTTP, srcset, done-fragment URL map and Restore button all OK.
- orchestrator: the probe's final verdict still says "browser-cache staleness RISK" even though every URL is versioned; wording only.

---

## Batch 4 — 2026-12-16 (review fixes)

### Completed
- [7.1] CHANGELOG describes the version as `<mtime>-<size>`
- [7.2] `get_upload_path_from_url()` segment check uses `explode` on normalized separators
- [7.3] Probe: API-free self-checks (a)–(e), per-size srcset check (f), success verdict reworded

### Files changed
- CHANGELOG.md, admin/Ilove_Img_Wm_Resources.php, tests/manual/verify-image-refresh.php

### Deviations
- orchestrator: fixed the `IMAGE_VERSION_ARG` docblock, which still said "(mtime)".

### Issues
- gate: phpcs clean; phpstan 0 errors in admin/*; probe only WP_CLI not-found errors. Probe re-run pending (user).

---
