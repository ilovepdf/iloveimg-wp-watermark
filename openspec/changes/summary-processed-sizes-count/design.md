# Design: Per-image size summary matches the detail and reports skipped/failed sizes

## Technical Approach

Two classes change: `admin/Ilove_Img_Wm_Process.php` writes the results and `admin/Ilove_Img_Wm_Resources.php` reads and renders them. No JS or SCSS changes are needed.

1. **One outcome per size, stored in the existing `iloveimg_watermark` meta.** Each entry keeps `watermarked` (`1` when applied, `null` otherwise) and gains `status` and `reason`. Old readers (`get_files_sizes()`, previous plugin version on rollback, `Ilove_Img_Wm_Backup::is_processed()`) see exactly what they saw before.
2. **One reader.** `Ilove_Img_Wm_Resources::get_size_outcome()` turns any stored entry, new or legacy, into `{status, reason}`. `get_sizes_summary()` counts outcomes. The summary text, the detail rows, `get_status_of_column()` and the "already watermarked" gate (`Process.php:117`, through `get_sizes_watermarked()`) all use these two functions, so they cannot disagree again. Today the count uses `isset()` (`Resources.php:295`) and the detail uses truthiness (`Resources.php:347-348`).
3. **The writer records every size it considers** (`full` plus `get_intermediate_image_sizes()`), and no size is dropped. Each size's API work (task, element, execute, download) runs in its own `try/catch`. A failure is logged through the existing `get_error_message()` (`error_log`), recorded as `failed/api_error`, and the loop goes on.
4. **The job outcome comes from the counts:** at least 1 applied means status 2 (done) and meta is written. 0 applied means status 0 (error), meta is not written, and an error message is returned, so the image stays eligible for another attempt.
5. **Rendering:** "Watermark applied to X of Y sizes" stays inside the existing `a.thickbox.iloveimg_sizes_watermarked` anchor (JS completion contract, `dev/js/common/rowStatus.js:34-35`, `dev/js/bulk/index.js:59`). Skipped and failed counts follow in a sibling span. Each detail row shows its outcome and reason.

Correctness finding outside the proposal (verified in `wp-includes/media.php:248-283`): when an image has no file for a registered size (it is smaller than that size), `wp_get_attachment_image_src()` returns the **full image URL** with `$image[3] === false`. Today the writer then watermarks the original file again, once per such size, and records each one as applied. This inflates the summary ("5 sizes") and stamps the full image several times. It is most likely the reported "too small" case. The design records such sizes as `skipped/file_missing`. This is not a size-threshold rule (the user rejected that). The size simply has no file of its own. See the decision below.

## Architecture Decisions

### Decision: Store the outcome as `status` + `reason` next to the legacy `watermarked` key

**Choice**: Store each size entry as `array( 'watermarked' => 1|null, 'status' => 'applied'|'skipped'|'failed', 'reason' => ''|'not_selected'|'file_missing'|'api_error' )`. `watermarked` is `1` if and only if `status === 'applied'`. `reason` is `''` for applied. The vocabulary lives in class constants on `Ilove_Img_Wm_Resources`, following the existing `IMAGE_VERSION_ARG` constant pattern.
**Alternatives considered**: (a) Overload `watermarked` with codes (`1`, `0`, `-1`, ...). Rejected: legacy `0`/`false` already exist with an unclear meaning, and old readers would misread them. (b) A separate `iloveimg_watermark_outcomes` meta. Rejected: a second record that can drift out of sync, and `is_processed()` and the overview counter would need to learn about it. (c) Store the SDK error message. Rejected: it may contain sensitive data. The message goes to `error_log` only.
**Rationale**: Additive and backward compatible. The previous version reads `watermarked` with the same meaning, so rollback is a plain revert. The vocabulary matches the compress mirror.
**Reversible**: Yes. Extra keys are ignored by older code. No migration in either direction.

### Decision: Truthiness is the single "applied" predicate; new entries are read by `status`

**Choice**: `get_size_outcome( $entry )`:
- If the entry is an array with `status` in the allowed set, use it. `reason` must be in the allowed set, otherwise it becomes `''`.
- Otherwise (legacy entry, or one with an unknown status): if `! empty( $entry['watermarked'] )` the outcome is `applied`, otherwise `skipped` with reason `''` (no details recorded). A non-array entry is treated as `skipped` with reason `''`.

`get_sizes_watermarked()` keeps its signature and returns `get_sizes_summary()['applied']`.
**Alternatives considered**: Keep `isset()`. Rejected: it counts `0`/`false` as applied while the detail says "Not applied". That is the root-cause conflict.
**Rationale**: Truthiness matches what the detail already shows and what the writer has always meant (`1` means applied). The skip gate uses the same predicate, so legacy all-`0` records become re-processable. Those sizes were never watermarked (spec: "Legacy record and the already-watermarked check").
**Reversible**: Yes.

### Decision: Order of the skip checks per size

**Choice**: For each size in `full` plus the intermediate sizes:
1. If the size is not in `iloveimg_field_sizes`: `skipped/not_selected`. No filesystem or API work.
2. If there is no URL (`! is_array( $image ) || empty( $image[0] )`): `skipped/file_missing`.
3. If the size is not `full` and `empty( $image[3] )` (WordPress returned the full image because the size was not generated): `skipped/file_missing`.
4. If the resolved source file is invalid (`is_valid_source_file()`): `skipped/file_missing`.
5. Otherwise apply the watermark. Success gives `applied`. Any `\Throwable` gives `failed/api_error`.

**Alternatives considered**: (a) Check the file before the selection (current order). Rejected: an unselected size with a missing file would show "file missing", which suggests a problem the user didn't cause. "Not selected" is the more actionable reason. (b) A new reason `not_generated` for step 3. Rejected: it widens the vocabulary shared with compress for something that is, from the user's view, "this size has no file". (c) Leave step 3 out (current behaviour). Rejected: the original file gets watermarked several times and the count is inflated, which is the bug being fixed.
**Rationale**: Every size gets exactly one outcome, reached through a fixed order, so Y (total rows) is stable and identical in summary and detail.
**Reversible**: Yes.

### Decision: Per-size `try/catch`, logged through `get_error_message()`

**Choice**: Move the API block (`Process.php:230-241`) into a new private method `apply_watermark_to_file( string $path_file, array $wm_options ): void`, which throws on failure. Wrap the call in `try { ... } catch ( \Throwable $e )`. The catch records `failed/api_error`, calls `$this->get_error_message( $e )` (it already writes the class, code, message and API details to `error_log`), and keeps the first returned message for the job-level error. `do_action( 'ilove_img_wm_completed', $images_id )` still fires once per applied size. The outer `catch` (`Process.php:273-284`) stays for failures outside the loop (backup, options, lock).
**Alternatives considered**: (a) Catch only SDK exceptions. Rejected: `get_element_params()` throws `\RuntimeException` for configuration problems, and the outer catch already uses `\Throwable`. (b) Stop the whole loop on 401 (all sizes will fail the same way). Rejected: the user chose to continue, a 401 consumes no credits, and it adds a special case (YAGNI).
**Rationale**: The user chose "mark failed and continue". It reuses the existing logging and the neutral-message policy (REQ-E1/E3), so no raw API text reaches the meta or the UI.
**Reversible**: Yes.

### Decision: Job outcome when nothing was applied

**Choice**: After the loop:
- **applied ≥ 1**: write the meta and set status 2, as today. Return `array( 'error' => false, 'images' => $images )`. The summary lists the skipped and failed sizes.
- **applied = 0, failed ≥ 1**: do **not** write `iloveimg_watermark`. Set status 0 and delete `iloveimg_watermark_started`. Return `array( 'error' => true, 'error_msg' => <failed sizes + first message>, 'images' => $images )`. Message: `sprintf( __( 'The watermark could not be applied. Failed sizes: %1$s. %2$s', 'iloveimg-watermark' ), implode( ', ', $failed_sizes ), $first_message )`. `$first_message` is the neutral or plugin-authored string from `get_error_message()`. Size names are registered slugs, and `Plugin.php:316` already escapes `error_msg`.
- **applied = 0, failed = 0** (every size skipped, for example the selected sizes don't exist for this small image): same as above (no meta, status 0), with `__( 'The watermark was not applied: none of the sizes selected in the settings has a file for this image.', 'iloveimg-watermark' )`.

**Alternatives considered**: (a) Write the meta with 0 applied and status 2 (what happens today in the all-skipped case). Rejected: `get_watermarked_files()` counts every row that has the meta, so the overview would count an untouched image as watermarked. The row would also say "done" while `get_status_of_column()` shows the Watermark button again on reload. (b) Write the meta but set status 0. Rejected: the same overview over-count, and `Backup::is_processed()` would also treat the meta as proof of modification.
**Rationale**: "Done" means at least one file changed. The 0-applied paths match the existing "no watermark configured" error (`Process.php:147-153`: status 0 plus a message), and the image stays eligible once settings or files are fixed. The extra `images` key on the error result is ignored by `Plugin.php:298-318` and lets the manual probe check outcomes.
**Reversible**: Yes.

### Decision: Rendering of the summary and the rows

**Choice**:
- Summary inside the existing anchor: `_n( 'Watermark applied to %1$s of %2$s size', 'Watermark applied to %1$s of %2$s sizes', $total )`.
- Right after the anchor, only when needed: `<span class="iloveimg-wm-sizes-outcome">` containing `_n( '%s skipped', '%s skipped', $skipped )` and/or `_n( '%s failed', '%s failed', $failed )`, joined by `, `. The class must not contain `iloveimg_sizes_watermarked` or `iloveimg_watermarking`, which the JS matches by substring.
- Detail cell text, from the private helper `get_outcome_label( array $outcome ): string`:
  - applied: "Applied" (existing string)
  - skipped/not_selected: "Skipped: not selected in the settings"
  - skipped/file_missing: "Skipped: this size has no file"
  - failed/api_error: "Failed: the watermark service returned an error"
  - skipped with no reason (legacy): "Skipped"

All output uses `esc_html` / `esc_html_x` with the `iloveimg-watermark` text domain. `render_watermark_details()` guards with `is_array( $_sizes )`.
**Alternatives considered**: (a) A third "Reason" column. Rejected: the thickbox is 550 px wide and one cell is enough. (b) Label legacy rows "Not applied". Rejected: the summary would then say "2 skipped" next to rows that say "Not applied". Using "Skipped" keeps summary and detail wording identical, which is the acceptance criterion. Spec wording note: legacy "not applied" rows are shown as "Skipped" with no reason.
**Rationale**: Y equals the number of rows by construction, and X equals the number of rows labelled "Applied". The JS contract is untouched.
**Reversible**: Yes.

## Data Flow

    watermark($id)
      │ skip gate: get_sizes_watermarked($id) > 0 ──→ return skipped (unchanged)
      │ config check, lock, status=1, ensure_backup, mark_processed (unchanged)
      ▼
    foreach size in [full, ...intermediate]
      ├─ not selected ─────────────→ entry(skipped, not_selected)
      ├─ no URL / not generated /
      │  invalid source ───────────→ entry(skipped, file_missing)
      └─ apply_watermark_to_file()
            ├─ ok ─────────────────→ entry(applied)   + do_action(completed)
            └─ throws ─────────────→ entry(failed, api_error) + error_log
      ▼
    applied ≥ 1 ? ── yes ─→ update meta, status=2 ─→ AJAX: render_watermark_done_fragment
                 └─ no ──→ status=0, no meta     ─→ AJAX: <p>error_msg</p>

Sequence (AJAX, one failing size):

    Browser        Plugin::ilove_img_wm_library   Process::watermark      iLoveIMG API     Resources
      │ POST ─────────────→│                          │                      │               │
      │                    │ watermark(id) ──────────→│                      │               │
      │                    │                          │ full: execute ──────→│ ok            │
      │                    │                          │ medium: execute ────→│ 5xx (throws)  │
      │                    │                          │   catch → failed, error_log          │
      │                    │                          │ large: execute ─────→│ ok            │
      │                    │                          │ update meta, status=2│               │
      │                    │←── error=false ──────────│                      │               │
      │                    │ render_watermark_done_fragment(id) ─────────────────────────────→│
      │                    │                          │   get_sizes_summary → get_size_outcome│
      │←── "applied to 2 of 5 sizes" + "2 skipped, 1 failed" + rows ─────────────────────────│

The media column (`get_status_of_column`), the attachment metabox (`Plugin.php:677-703`) and the poll endpoint (`Plugin.php:441`) all render through `render_watermark_details()`, so they all show the same numbers.

## Contracts

Cross-plugin vocabulary (the compress mirror MUST use the same keys and values):

| Key | Values | Notes |
|-----|--------|-------|
| `status` | `applied`, `skipped`, `failed` | Always present on entries written by this version |
| `reason` | `''` (applied), `not_selected`, `file_missing`, `api_error` | Compress adds `not_reduced`. `file_missing` covers no URL, size not generated (`$image[3]` false for a non-`full` size) and invalid source file |
| `watermarked` (watermark) | `1` when applied, else `null` | Legacy key kept for rollback and old readers |

| Name | Kind | Declared in | Consumed by |
|------|------|-------------|-------------|
| `iloveimg_watermark` meta entry `{watermarked, status, reason}` | type (post meta) | `admin/Ilove_Img_Wm_Process.php` | `admin/Ilove_Img_Wm_Resources.php`, `admin/Ilove_Img_Wm_Backup.php` (non-empty check only), `tests/manual/verify-size-summary.php` |
| `Ilove_Img_Wm_Resources::SIZE_STATUS_APPLIED / SIZE_STATUS_SKIPPED / SIZE_STATUS_FAILED / SIZE_REASON_NOT_SELECTED / SIZE_REASON_FILE_MISSING / SIZE_REASON_API_ERROR` | const | `admin/Ilove_Img_Wm_Resources.php` | `admin/Ilove_Img_Wm_Process.php`, `tests/manual/verify-size-summary.php` |
| `Ilove_Img_Wm_Resources::get_size_outcome( $entry ): array{status: string, reason: string}` | func | `admin/Ilove_Img_Wm_Resources.php` | `admin/Ilove_Img_Wm_Resources.php`, `tests/manual/verify-size-summary.php` |
| `Ilove_Img_Wm_Resources::get_sizes_summary( $image_id ): array{applied: int, skipped: int, failed: int, total: int}` | func | `admin/Ilove_Img_Wm_Resources.php` | `admin/Ilove_Img_Wm_Resources.php`, `tests/manual/verify-size-summary.php` |
| `Ilove_Img_Wm_Resources::get_sizes_watermarked( $column_id ): int` (signature unchanged, now counts applied outcomes) | func | `admin/Ilove_Img_Wm_Resources.php` | `admin/Ilove_Img_Wm_Process.php`, `admin/Ilove_Img_Wm_Plugin.php` |
| `Ilove_Img_Wm_Process::watermark()` result: the 0-applied error branches add `images` | func | `admin/Ilove_Img_Wm_Process.php` | `admin/Ilove_Img_Wm_Plugin.php` (ignores it), `tests/manual/verify-size-summary.php` |
| `a.iloveimg_sizes_watermarked` anchor (unchanged) | endpoint (HTML contract) | `admin/Ilove_Img_Wm_Resources.php` | `dev/js/common/rowStatus.js`, `dev/js/bulk/index.js` |

## File Changes

| File | Action | Description |
|------|--------|-------------|
| `admin/Ilove_Img_Wm_Resources.php` | Modify | Add outcome constants, `get_size_outcome()`, `get_sizes_summary()` and private `get_outcome_label()`. `get_sizes_watermarked()` delegates to the summary. `render_watermark_details()` renders "X of Y" in the existing anchor, adds the skipped/failed span and labels each row with its outcome and reason |
| `admin/Ilove_Img_Wm_Process.php` | Modify | Record an outcome for every size (skip order above, including the not-generated check). Add private `apply_watermark_to_file()` and a per-size `try/catch` that logs through `get_error_message()`. Decide the job outcome from the counts (no meta and status 0 when nothing is applied). Update the `watermark()` docblock |
| `tests/manual/verify-size-summary.php` | Create | WP-CLI probe (pattern of `tests/manual/verify-bulk-skip.php`): fixtures for derivation and rendering, plus writer scenarios that make no successful API call |
| `CHANGELOG.md` | Modify | `[Unreleased]` → Fixed: summary shows "applied X of Y sizes" with skipped/failed sizes and reasons; a failing size no longer discards the others; sizes WordPress did not generate are no longer watermarked onto the full image; legacy `0`/`false` sizes are no longer treated as watermarked |
| `languages/iloveimg-watermark.pot` | Modify | Regenerate with `npm run i18n:pot` (`.github/scripts/make-pot.mjs`). `.po`/`.mo` files are not edited: the new strings stay in English until translated, and the old "Watermark applied to %s sizes" string becomes unused |

## New Modules

None

## Test Strategy

There are no automated tests in this project (no PHPUnit, out of scope). The gates are `vendor/bin/phpstan analyse --memory-limit=-1`, `vendor/bin/phpcs -s ./` and `npm run build` (no JS changes, but the `.pot` script runs the build).

| Component | Test type | Key scenarios | Notes |
|-----------|-----------|---------------|-------|
| `get_size_outcome` / `get_sizes_summary` / `get_sizes_watermarked` | manual probe (WP-CLI) | New entries for each status and reason; legacy `1`/`null`/`0`/`false`; non-array entry; unknown status falls back to legacy rules; empty or non-array meta gives zeros | Fixture meta on a dedicated attachment, restored in `finally` |
| `render_watermark_details` | manual probe (WP-CLI, output buffer) | 2/2/1 mixed shows "2 of 5", "2 skipped", "1 failed" and 5 rows with reasons; all applied shows "5 of 5" and no outcome span; legacy 3×`1` + 2×`0` shows "3 of 5" and 2 "Skipped" rows; anchor still has class `iloveimg_sizes_watermarked`; outcome span class has neither JS substring | Escaping check: a size key containing `<b>` is printed escaped |
| `watermark()` skip gate | manual probe | Legacy all-`0` record is not refused; 1 applied + 1 failed is refused (`skipped => true`) | Configured sizes come from a `pre_option_iloveimg_options_watermark` filter, nothing is saved |
| `watermark()` writer, no API | manual probe | Selected sizes = an unregistered name: every size `not_selected`, error, status 0, meta not written. A temporary `add_image_size()` that is not generated for the attachment, selected: `file_missing` for it, others `not_selected`, error, no meta. `ilove_img_wm_completed` fires 0 times | Uses the `images` key of the error result. No quota used |
| `watermark()` writer, API failure | manual probe, opt-in `--with-api` | Bogus project keys via `pre_option_iloveimg_proyect`, `full` selected: `failed/api_error`, error names `full`, message is the neutral 401 text (no raw API text), status 0, no meta | Makes an outbound call to the iLoveIMG API (fails authentication, no credits). Off by default |
| Mid-job failure then continue | manual QA (UI) | On a test image, overwrite one selected intermediate file (e.g. `medium`) with non-image bytes (non-empty, so it passes `is_valid_source_file()` and the API rejects it). Watermark the image: the other selected sizes are applied, `medium` shows "Failed", the summary shows "1 failed" and the status is done | Needs real credentials and quota. Documented as a manual step, not automated |
| Backup behaviour (`openspec/specs/image-backup/spec.md`) | regression (existing probe) | Run `tests/manual/verify-backup-registry.php` and `tests/manual/verify-bulk-skip.php` unchanged; both must still PASS | `ensure_backup` / `mark_processed` order is untouched |

## Round 2 Addendum (verify findings)

Decided by the orchestrator with the user after verify round 1; mirrored in both plugins.

1. **Shared-file dedup.** Keep a `$processed_paths` map (resolved absolute path → first size name) in the writer loop. After the file checks and the "not selected" check, if the path was already sent for another size, record `skipped` with new reason constant `SIZE_REASON_SHARED_FILE` (`'shared_file'`, label "Skipped: same file as another size") and do not call the service. Add the path to the map before the service call, so a failed call is not retried for an alias. *Why a new reason*: `file_missing` would be false for an existing file; the vocabulary is extended in both plugins together (reversible: older readers treat unknown reasons via the legacy keys, which stay `null`/not applied).
2. **Processed marker rollback.** Read `$was_processed = Ilove_Img_Wm_Backup::is_processed( $id )` before `mark_processed()`. Track `$file_written` (set to true immediately before any call that may write the image file: download / resize / compress). On every error exit after `mark_processed()` (the "nothing applied" branch and the outer catch, e.g. a 401), if `! $was_processed && ! $file_written`, call a new `Ilove_Img_Wm_Backup::unmark_processed( int $id )` (deletes only `PROCESSED_META`; placed next to `mark_processed()`). Backups created during the job are kept (they hold the unmodified original; "an existing backup is never replaced" still holds). *Why*: the marker is shared by both plugins and means "file modified"; leaving it after a no-op job blocks the first backup when backups were off.
3. **Compress only:** `$image[3]` read with `empty()` instead of `true !==` to avoid an undefined-key warning when filters return a 3-element array.

### Round 3 refinement (verify round 2)

- On every error exit, roll the marker back **before** resetting `iloveimg_status_watermark` to 0, so a concurrent compress job never sees "status free + marker still set". Known residual: a narrow cross-plugin race remains (documented, not solved).
