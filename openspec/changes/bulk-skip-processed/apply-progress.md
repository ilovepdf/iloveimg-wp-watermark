# Apply Progress: bulk-skip-processed

## Batch 1 — 2026-12-21 14:30

### Completed
- [1.1] Guard branches in `watermark()` (already watermarked → skip result; in flight → error result), private `is_job_in_flight()`
- [1.2] Skip marker `<span class="iloveimg-skipped" hidden></span>` in `ilove_img_wm_library()`
- [2.1] `isSkippedFragment()` in rowStatus.js + CONTRACT note
- [2.2] Queue classifies skips before done; resolves `{ succeeded, failed, skipped }`
- [2.3] Bulk pre-filter, empty-after-filter info notice, skip-aware summary strings
- [3.1] WP-CLI probe `tests/manual/verify-bulk-skip.php`, guard checks (a)–(g)
- [3.2] Handler checks in the probe (skip, in flight, invalid nonce)
- [4.1] CHANGELOG `[Unreleased]` → `### Fixed` entry

### Files changed
- admin/Ilove_Img_Wm_Process.php (modified)
- admin/Ilove_Img_Wm_Plugin.php (modified)
- tests/manual/verify-bulk-skip.php (created)
- dev/js/common/rowStatus.js (modified)
- dev/js/bulk/queue.js (modified)
- dev/js/bulk/index.js (modified)
- CHANGELOG.md (modified)

### Deviations
- 3.1: options are isolated with a process-local `pre_option_iloveimg_options_watermark` filter (sizes emptied, backup forced on) for the whole run instead of update_option + restore; only `iloveimg_wm_queue_lock` is snapshotted/restored. Guarantees no API call even if the guard regresses.

### Issues
None

Worker-reported checks: `php -l`, `vendor/bin/phpcs -s`, `vendor/bin/phpstan analyse` clean; `npm run build` passes. Probe not yet run against the site (gate 3.3).

---

## Batch 2 — 2026-12-21 15:00

### Completed
None (3.3 PARTIAL, left `[ ]`)

### Files changed
None

### Deviations
None

### Issues
- 3.3: PARTIAL — static gates green for the change: phpstan `[OK] No errors`; `php -l` clean on the 3 changed PHP files; phpcs on the 3 changed PHP files 0 errors/0 warnings; `npm run build` exit 0. Full-repo `phpcs -s ./` fails only on untracked `.claude/*.js` framework tooling (pre-existing, not part of this change). Probe NOT run: `wp` not on PATH; system PHP 8.4 lacks mysqli; Local's bundled PHP binaries miss shared libs (libtidy / libreadline); no `mysql` client. No attachment chosen, nothing touched, no API credits used.
- orchestrator: probe must be run from Local's "Open site shell" (`wp eval-file tests/manual/verify-bulk-skip.php <attachment-id>`), or after fixing the CLI environment.

---

## Batch 3 — 2026-12-21 15:30

### Completed
- [3.4] Manual browser checklist — all items reported OK by the user (mixed selection, only-watermarked, stale page, failures, ineligible rows, own submenu, no leftover spinner, single/all/restore/auto-upload regressions)

### Files changed
None

### Deviations
None

### Issues
- gate: 3.3 remains `[ ]` — WP-CLI probe `tests/manual/verify-bulk-skip.php` never executed (local CLI environment cannot load WordPress); user chose to proceed without it. Static gates for the changed files are green.

---
