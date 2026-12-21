# Design: Bulk watermark skips already-watermarked images

## Technical Approach

The fix sits on the server, with a small client layer on top.

1. **Server guard in `Ilove_Img_Wm_Process::watermark()`** (admin/Ilove_Img_Wm_Process.php:87). It goes right after
   the MIME check (line 96-105) and before the credentials/size validation (107-127), the queue lock (130) and every
   status write. It has two branches:
   - **Already watermarked** (same predicate the row UI uses to show the done anchor): return
     `array( 'error' => false, 'skipped' => true, 'images' => <current iloveimg_watermark meta> )`. It touches no
     file, status, timestamp, marker or backup, and makes no API call.
   - **Fresh in-flight job for this ID** (`iloveimg_status_watermark == 1` and `iloveimg_watermark_started` younger
     than `ILOVE_IMG_WM_PROCESS_TIMEOUT`): return an `error => true` result without starting a job. The existing
     handler branch (Plugin.php:301-308) already sees status 1 and emits the `.iloveimg_watermarking` poll fragment,
     so the client attaches to the running job.
2. **AJAX trigger handler `ilove_img_wm_library()`** (Plugin.php:272-317). The nonce → `upload_files` → `edit_post`
   order does not change. On `! error` it still calls `render_watermark_done_fragment()`. When `skipped` is set it
   also echoes the cross-repo skip marker `<span class="iloveimg-skipped" hidden></span>`. The response stays HTTP
   200 HTML, and there is no new endpoint.
3. **Client** (`dev/js`):
   - `rowStatus.js` gains `isSkippedFragment()` next to `isDoneFragment()`.
   - `queue.js` checks for a skip before it checks for done, counts `skipped`, and resolves
     `{ succeeded, failed, skipped }`.
   - `bulk/index.js` pre-filters the checked rows. It leaves out rows that are done in the DOM or in flight, handles
     the case where nothing is left after filtering (`preventDefault` plus an info notice, so the submit never falls
     through to `js_required`), and reports skipped items in the summary.
   - "Watermark all" (`dev/js/watermark/index.js`) does not change (see the decision below).
4. **Manual WP-CLI probe** `tests/manual/verify-bulk-skip.php` exercises the guard and the handler without API
   calls.

All entry points go through `watermark()`: the bulk action, "Watermark all", the single button and the
auto-watermark loopback. So the guard covers every path, and it also removes the gate-busy downgrade of a finished
row (Process.php:135-139, 236-240), because a watermarked row now returns before the gate.

## Architecture Decisions

### Decision: "Already watermarked" predicate = at least one watermarked size in `iloveimg_watermark` meta

**Choice**: `Ilove_Img_Wm_Resources::get_sizes_watermarked( $id ) > 0` (Resources.php:286-301). The meta is
non-empty and at least one size has `watermarked` set.
**Alternatives considered**:
- `iloveimg_status_watermark == 2`. Rejected because it is unreliable: `process_attachment()` resets it to 0
  (Plugin.php:507) and the gate branch downgrades it (Process.php:135-139).
- `Ilove_Img_Wm_Backup::is_processed()` (Backup.php:188-192). Rejected because it is cross-plugin: it is true for
  compress-only images and would block their first watermark.
- Raw `! empty( iloveimg_watermark )`, as the proposal words it. Rejected as a refinement. `watermark()` stores
  `'watermarked' => null` for sizes outside the configured set (Process.php:191), and `isset(null)` is false. A
  meta in which no size was watermarked therefore makes `get_status_of_column()` render a Watermark **button**
  (Resources.php:464), not the done anchor. With raw non-empty, that row could never be processed, and a skip
  response would carry no `a.iloveimg_sizes_watermarked`. Such an image has no watermark pixels, so processing it
  is correct.

**Rationale**: the server skip set matches exactly the rows the UI shows as done. The same predicate drives the
button visibility, "Watermark all" collection and the skip, so the client's pre-filter (done anchor in the DOM) and
the server agree by construction. Only Restore deletes the meta (Backup.php:267-285), so the predicate survives the
status resets. It still matches the proposal's intent: the plugin-specific result meta.
**Reversible**: Yes. It is a read-only predicate. Reverting the guard restores the old behaviour with no data
cleanup.
**Mirror note**: compress must use its equivalent "count of compressed sizes > 0" over `iloveimg_compress`, not
raw non-empty.

### Decision: Guard placement, after the MIME check and before the credentials/size validation

**Choice**: insert the two guard branches between line 105 and line 107.
**Alternatives considered**: after the size validation (line 127), as the proposal literally says. Rejected because
the "no sizes configured" branch writes `iloveimg_status_watermark = 0` (line 122). A watermarked row (status 2),
or worse an in-flight row (status 1), would be clobbered before the guard runs, which breaks "touch nothing".
**Rationale**: the guard needs neither credentials nor config. Putting it first is the only position that meets
"before any status write". The MIME check stays first, so non-images keep their current error.
**Reversible**: Yes.

### Decision: Skip result shape is `error => false, skipped => true, images => meta`

**Choice**: a success-shaped result with an additive `skipped` key.
**Alternatives considered**: `error => true` with a "already watermarked" message. Rejected because the handler
would print `<p>error</p>` and the client would count a failure.
**Rationale**: "already done" is not an error. Existing callers that read `! $result['error']` and `images`
(Plugin.php:298, tests/manual/verify-image-refresh.php:166) keep working and get the real, existing meta. The key is
additive, as the cross-repo contract requires.
**Reversible**: Yes.

### Decision: In-flight check is own-plugin status 1 with a fresh timestamp; status 3 is not in-flight

**Choice**: a private `is_job_in_flight( int $id ): bool` in Process. It returns true when status is `1` and
`iloveimg_watermark_started` is set and younger than `ILOVE_IMG_WM_PROCESS_TIMEOUT`. This is the same freshness
rule as `release_stalled_processes()` (Process.php:708-724) and `reset_if_stale()` (Resources.php:411-441). It writes
nothing.
**Alternatives considered**:
- Reuse `Ilove_Img_Wm_Backup::is_in_flight()` (Backup.php:557). Rejected because it is private and cross-plugin. A
  compress job on the same ID is already handled by the gate (Process.php:151-153) as "queued".
- Reuse `reset_if_stale()`. Rejected because it writes (it resets stale rows), and the guard must not write.
- Treat status 3 as in-flight. Rejected because status 3 means "deferred, no worker". The client re-queues it
  (`MAX_QUEUE_RETRIES`), so refusing status 3 would make the deferred job unstartable.

**Rationale**: this is the smallest check that stops a second concurrent job for the same ID when the gate has free
slots. It does not replace an atomic per-attachment lock, which stays out of scope.
**Reversible**: Yes.

### Decision: Skip marker element and client detection order

**Choice**: on skip, the handler echoes `<span class="iloveimg-skipped" hidden></span>` after the normal done
fragment (fixed cross-repo contract). The client adds `isSkippedFragment( html )` in `dev/js/common/rowStatus.js`
as a substring check for `iloveimg-skipped`, the same style as `isDoneFragment`. `queue.js` evaluates it **before**
`isDoneFragment`.
**Alternatives considered**: a JSON response or HTTP status for skip. Rejected because it breaks the HTML-fragment
contract and the proposal rejected it. A DOM-parsing check was also considered and rejected because it is
inconsistent with the existing substring predicates.
**Rationale**: the fragment is still a valid done fragment, so the row cell is updated by the same
`applyFragment` / `applyOverviewCounts` code. The marker string contains neither `iloveimg_watermarking` nor
`iloveimg_sizes_watermarked`, so it cannot collide with the existing substring checks.
**Known limit**: the marker only comes from the trigger response. If the trigger is cut and the client falls back
to polling, the poll returns the plain done fragment and the item is counted as watermarked. This is unlikely,
because the skip path returns in milliseconds with no API work, and it is harmless because no file is touched.
**Reversible**: Yes.

### Decision: Client pre-filter keys off DOM state; the server stays authoritative

**Choice**: in `bulk/index.js`, for each checked checkbox, look at `cb.closest( 'tr' )`:
- the row contains `a.iloveimg_sizes_watermarked` → skipped locally (already watermarked);
- the row contains `button.iloveimg-watermark[disabled]` → skipped locally (in progress);
- otherwise → sent.

Rows with neither marker (non-image rows, or rows showing "Sign up required" / "Go to settings") are sent as today
and keep their current server outcome. "No button" never means "watermarked".
**Alternatives considered**: a client-only filter with no server guard. Rejected because the DOM can be stale (other
tabs, the auto-watermark loopback) and the loopback, single button and "Watermark all" bypass it.
**Rationale**: it saves pointless requests in the common case and lets the "everything filtered" case end without a
request. Correctness still comes from the server guard.
**Reversible**: Yes.

### Decision: Empty-after-filter handling

**Choice**: if at least one checkbox was checked but nothing is left after filtering, call `event.preventDefault()`
and show an `info` notice, "No images to watermark: the selected images are already watermarked or being
processed.", then return. If no checkbox is checked at all, keep today's behaviour (out of scope, unchanged).
**Alternatives considered**: returning without `preventDefault`. Rejected because WP submits natively and
`handle_bulk_watermark_action()` redirects with `js_required` (Plugin.php:813-821), which is a misleading message.
**Reversible**: Yes.

### Decision: Summary counts and strings

**Choice**: `skippedTotal = preSkipped + result.skipped`. The banner total is the number of IDs actually sent.
Notices:
- `skippedTotal === 0`: keep the two existing strings unchanged, so existing translations stay valid.
- `skippedTotal > 0 && failed === 0`: `'%1$d watermarked, %2$d skipped.'` The notice type is `success`, or `info`
  when `succeeded === 0`.
- `skippedTotal > 0 && failed > 0`: `'%1$d watermarked, %2$d skipped, %3$d failed.'` with type `warning`.

Every new string gets a `/* translators: */` comment in the `iloveimg-watermark` text domain.
**Alternatives considered**: separate "already watermarked" and "in progress" counters. Rejected under YAGNI: one
"skipped" count meets the success criteria, and the info notice for the fully filtered case explains both reasons.
**Reversible**: Yes.

### Decision: "Watermark all" gets no JS change

**Choice**: leave `dev/js/watermark/index.js` untouched.
**Alternatives considered**: add skipped counting to its summary. Rejected under YAGNI.
**Rationale**: "Watermark all" collects only rows that render `button.iloveimg-watermark`. That button is rendered
exactly when the skip predicate is false (Resources.php:464), so a server skip there needs a stale DOM. When it does
happen, `runQueue` still calls `onFileDone( id, true, html )`, so the row is updated to its done state and nothing
is stuck. The summary omits the skipped item from the "watermarked" count, which is accurate (this run did not
watermark it) and never shows it as failed. In-flight (disabled) buttons it collects get the poll fragment and
settle as before.
**Reversible**: Yes. If this needs handling later, it is a local change in the `.then` handler.

### Decision: Auto-watermark loopback needs no change

**Rationale**: `async_watermark()` posts non-blocking (`timeout 0.01`, `blocking false`, Plugin.php:555-559), so the
response body is never read. A skipped image returns the done fragment and the marker with HTTP 200, writes nothing
and logs nothing. A watermarked image with no backup record that is re-dispatched through `has_backup()`
(Plugin.php:515) is now harmlessly skipped instead of watermarked twice. Its status stays at the 0 written by
`process_attachment()` (Plugin.php:507). That is pre-existing behaviour and the row UI keys off the meta, so it is
left alone ("touch nothing").

## Data Flow

### Bulk action (upload.php / own submenu)

```
User        bulk/index.js            queue.js (runQueue)        admin-ajax ilove_img_wm_library     Process::watermark()
 |  submit "Watermark"  |                     |                              |                                |
 |--------------------->|                     |                              |                                |
 |                      | checked rows:       |                              |                                |
 |                      |  done anchor -> preSkipped++                       |                                |
 |                      |  disabled btn -> preSkipped++                      |                                |
 |                      |  else -> ids[]      |                              |                                |
 |                      | ids empty && checked>0: preventDefault + info notice, STOP                          |
 |                      | preventDefault, banner                             |                                |
 |                      |-- runQueue(ids) --->|                              |                                |
 |                      |                     |-- POST id,imgnonce --------->| nonce -> upload_files -> edit_post|
 |                      |                     |                              |-- watermark(id) -------------->|
 |                      |                     |                              |                                | MIME invalid -> error
 |                      |                     |                              |                                | sizes_watermarked>0 -> {error:false, skipped:true}
 |                      |                     |                              |                                | status 1 fresh -> {error:true} (no write)
 |                      |                     |                              |                                | else: creds/sizes -> lock -> gate -> job (unchanged)
 |                      |                     |                              |<-------------------------------|
 |                      |                     |   skipped: done fragment + <span class="iloveimg-skipped" hidden>  (200)
 |                      |                     |   done:    done fragment                                          (200)
 |                      |                     |   status 1/3: .iloveimg_watermarking div  -> poll (202 while busy)
 |                      |                     |   error:   <p>msg</p>                                             (200)
 |                      |                     |<-----------------------------|                                |
 |                      |                     | classify: isSkippedFragment -> skipped++, onFileDone(id,true,html)
 |                      |                     |           isDoneFragment    -> succeeded++                  |
 |                      |                     |           hasPollDiv        -> requeue (<=5) / failed       |
 |                      |                     |           else              -> failed++                     |
 |                      |<-- {succeeded, failed, skipped}                    |                                |
 |<-- notice: N watermarked, preSkipped+skipped skipped[, F failed]          |                                |
```

### Guard inside `watermark()`

```
watermark(id)
  ├─ MIME not accepted ─────────────→ return error (unchanged)
  ├─ get_sizes_watermarked(id) > 0 ─→ return { error:false, skipped:true, images:meta }   ← NEW, no writes
  ├─ is_job_in_flight(id) ──────────→ return { error:true, error_msg }                    ← NEW, no writes
  ├─ creds + configured sizes ───────→ (unchanged; may write status 0)
  ├─ acquire_queue_lock / gate ──────→ (unchanged)
  └─ status=1 → ensure_backup → mark_processed → API → meta → status=2
```

## Contracts

| Name | Kind | Declared in | Consumed by |
|------|------|-------------|-------------|
| `watermark()` return key `skipped` (`bool`, only on the skip path, with `error => false` and `images`) | type | `admin/Ilove_Img_Wm_Process.php` | `admin/Ilove_Img_Wm_Plugin.php` |
| Skip marker `<span class="iloveimg-skipped" hidden></span>` (HTTP 200, appended after the done fragment); cross-repo, shared with iloveimg-wp-compress | endpoint | `admin/Ilove_Img_Wm_Plugin.php` | `dev/js/common/rowStatus.js` |
| `isSkippedFragment( html ): boolean` | func | `dev/js/common/rowStatus.js` | `dev/js/bulk/queue.js` |
| `runQueue(...)` resolves `{ succeeded, failed, skipped }` (additive) | func | `dev/js/bulk/queue.js` | `dev/js/bulk/index.js` (`dev/js/watermark/index.js` ignores `skipped`) |

## File Changes

| File | Action | Description |
|------|--------|-------------|
| `admin/Ilove_Img_Wm_Process.php` | Modify | Add the skip and in-flight guard branches after the MIME check in `watermark()`. Add the private `is_job_in_flight( int $id ): bool`. Update the `@return` docblock to mention `skipped`. |
| `admin/Ilove_Img_Wm_Plugin.php` | Modify | In `ilove_img_wm_library()`, echo the skip marker after `render_watermark_done_fragment()` when `! empty( $images['skipped'] )`. Guard order is unchanged. |
| `dev/js/common/rowStatus.js` | Modify | Add the exported `isSkippedFragment()` and a CONTRACT note in the header for `iloveimg-skipped`. |
| `dev/js/bulk/queue.js` | Modify | Add the `skipped` counter and a classification branch before `isDoneFragment` that calls `onFileDone( id, true, html )`. Resolve `{ succeeded, failed, skipped }`. Update the JSDoc. |
| `dev/js/bulk/index.js` | Modify | Pre-filter rows, handle the empty-after-filter case (`preventDefault` plus an info notice), use the sent count as the banner total, and add the summary strings with skipped. |
| `tests/manual/verify-bulk-skip.php` | Create | WP-CLI probe for the guard and the handler (see Test Strategy). Same layout as `tests/manual/verify-backup-registry.php`. |
| `CHANGELOG.md` | Modify | `[Unreleased]` → Fixed: bulk watermark no longer re-watermarks already-watermarked images, and skipped images are reported. |

## New Modules

None

## Test Strategy

| Component | Test type | Key scenarios | Notes |
|-----------|-----------|---------------|-------|
| `Ilove_Img_Wm_Process::watermark()` guard | manual (WP-CLI probe `tests/manual/verify-bulk-skip.php <id>`, run as `wp eval-file … --user=<admin>`) | (1) The attachment has watermarked-size meta: the result is `error=false, skipped=true`. Status, `_started`, the processed marker, the backup record, file hash and mtime of every size, and the `iloveimg_watermark` meta are unchanged. `ilove_img_wm_completed` fired 0 times (no API). (2) Same as (1) while the queue lock is held: status stays 2 (no downgrade to 3). (3) No result meta, status 1 with a fresh `_started`: the result is `error=true`, status, timestamp and files are unchanged, and the hook fired 0 times. (4) Meta present but no size watermarked (all `null`) is **not** skipped. The probe asserts only that the predicate is false, through the handler, without letting the API run (the configured sizes are emptied temporarily so the job stops at size validation), then restores the options. | Labelled checks with PASS/FAIL and a non-zero exit on failure. Snapshot the metas and options and restore them in `finally`. No API calls. The probe aborts if the attachment is not an accepted image. |
| `ilove_img_wm_library()` handler | manual (same probe) | Set `$_POST` `id` and `imgnonce` (`wp_create_nonce( 'iloveimg_watermark_nonce' )`), neutralise `wp_die` with the `wp_die_ajax_handler` filter, and capture output with `ob_start`. Skip case: the output contains `iloveimg_sizes_watermarked` **and** `iloveimg-skipped`. In-flight case: the output contains `iloveimg_watermarking` and not `iloveimg-skipped`. | Mirrors the handler-invocation technique in `verify-image-refresh.php` (RESTORE step). |
| Bulk JS (`bulk/index.js`, `queue.js`, `rowStatus.js`) | manual browser (after `npm run build`) | Mixed selection (watermarked and clean): only the clean images are sent (check the Network tab) and the notice reads "X watermarked, Y skipped." Only watermarked images selected: no request is sent, an info notice appears, and there is no `js_required` redirect. A row in flight in another tab is excluded. Stale DOM (watermark in tab B, bulk in tab A): the server skip updates the row to done and it is counted as skipped. No spinner or disabled button stays stuck. Same checks on the own submenu (`images-filter`, `image[]`). | No JS test infrastructure exists; do not add one (YAGNI). |
| Regression | manual | The single-row button still watermarks. "Watermark all" still processes and reports. Restore then watermark works (`verify-image-refresh.php` still passes: Restore clears the meta). Auto-watermark on upload still runs once. | Quality gates: `vendor/bin/phpstan analyse --memory-limit=-1`, `vendor/bin/phpcs -s ./`, `npm run build`. |
