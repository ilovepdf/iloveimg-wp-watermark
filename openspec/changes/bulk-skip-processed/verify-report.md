# Verify Report: bulk-skip-processed

## Round 1

**Round 1 Verdict: FAIL**
> FAIL on any CRITICAL/HIGH finding (reviewer or security) OR any failing test/build/lint.
> PASS otherwise.

Tasks: 9/10 complete. Incomplete: **3.3** (quality gates + run the WP-CLI probe) — core testing task → HIGH (R1-TST1).

Area context: none resolved for the changed files (`sdd-batch.js --area-files` → `areaContext: []`, no warnings).
Project map: `staleness.status: stale` — agents were told to verify against source; refresh with `/sdd-map-refresh --incremental`.

---

## Spec Compliance (crombie-reviewer)

Evidence sources: **Probe** = `tests/manual/verify-bulk-skip.php` (written, NOT executed); **Browser** = manual checklist 3.4, executed by the user, all OK.
Manual browser checks are counted as passing tests here (no automated JS/PHP test infra exists, per `rules.verify`).

| Requirement | Scenario | Evidence (code / test) | Result |
|-------------|----------|------------------------|--------|
| REQ-01: Server refuses to re-watermark | Direct request for a watermarked image | `admin/Ilove_Img_Wm_Process.php:112-118` / Probe (a) not run | UNTESTED |
| REQ-01 | Watermarked image while the processing queue is busy | `Ilove_Img_Wm_Process.php:112-118` (before lock) / Probe (b) not run | UNTESTED |
| REQ-01 | Watermarked image whose status was reset | meta-based predicate, `Ilove_Img_Wm_Process.php:112` / Probe (c) not run | UNTESTED |
| REQ-01 | Image only compressed by the sibling plugin | `get_sizes_watermarked()` reads watermark meta only / Probe (g) not run | UNTESTED |
| REQ-01 | Restored image can be watermarked again | normal path after restore / Browser 3.4 (restore item) | COMPLIANT |
| REQ-02: No second job for in-flight image | Bulk selection includes an image being watermarked | `Ilove_Img_Wm_Process.php:120-126`, `:283-303` (`is_job_in_flight`) / Probe (e) not run | UNTESTED |
| REQ-02 | Queued image is retried | status 3 not in flight → normal path / indirect via Browser "Watermark all" | PARTIAL |
| REQ-02 | Result with no watermarked size | `get_sizes_watermarked()` counts only set sizes / Probe (f) not run | UNTESTED |
| REQ-02 | Stale in-flight image | `is_job_in_flight` timeout compare, `Ilove_Img_Wm_Process.php:283-303` / no test | UNTESTED |
| REQ-03: Authorization unchanged | Unauthorized request for a watermarked image | `admin/Ilove_Img_Wm_Plugin.php:278-293` (unchanged guards), marker `:298-304` / Probe handler check not run | UNTESTED |
| REQ-04: Bulk action skips watermarked | Mixed selection | `dev/js/bulk/index.js` pre-filter + summary, `dev/js/bulk/queue.js` skip branch / Browser | COMPLIANT |
| REQ-04 | Only watermarked images selected | `index.js` `preventDefault` + info notice / Browser | COMPLIANT |
| REQ-04 | Watermarked image without a backup, then restore | guard before `ensure_backup` / Probe (d) not run | UNTESTED |
| REQ-04 | Selection includes an image changed after the page loaded | server guard + `queue.js` `onFileDone( id, true, html )` / Browser | COMPLIANT |
| REQ-04 | Selection includes failures | `index.js` three-count warning string / Browser | COMPLIANT |
| REQ-04 | Ineligible or non-image attachments in the selection | `index.js` pre-filter selectors / Browser | COMPLIANT |
| REQ-04 | Plugin's own media page | same code path (`images-filter`) / Browser | COMPLIANT |
| REQ-05: No stuck rows | Skipped row after a bulk run | `queue.js` done-fragment application / Browser | COMPLIANT |
| REQ-06: No regression | Single action on an image without a watermark | `dev/js/watermark/index.js` unchanged / Browser | COMPLIANT |
| REQ-06 | Watermark all | unchanged entry point via `watermark()` / Browser | COMPLIANT |

Compliance summary: 10/20 scenarios compliant (9 UNTESTED, 1 PARTIAL, 0 MISSING). Code for every scenario is present and matches the spec by static review; the gap is runtime evidence for all server-side guard scenarios.

- R1-SC1 HIGH `tests/manual/verify-bulk-skip.php` — 9 server-side scenarios (REQ-01 ×4, REQ-02 ×3, REQ-03 ×1, REQ-04 "without a backup") have no executed test; only the unrun probe covers the no-write guarantees (status, timestamps, file hash, backup record) → run `wp eval-file tests/manual/verify-bulk-skip.php <attachment-id> --user=<admin>` from Local's "Open site shell".
- R1-SC2 MEDIUM — "Queued image is retried" only indirectly covered → add a probe check with status 3, or accept the indirect coverage.

---

## Code Review (crombie-reviewer)

Reviewer verdict: APPROVE_WITH_COMMENTS (condition: run the WP-CLI probe before merge/release). `code-scan.js`: 0 findings.

Design adherence: all design decisions followed (predicate `get_sizes_watermarked > 0`; guard after MIME check and before size validation/lock/writes; result shape `error=false, skipped=true, images=meta`; read-only `is_job_in_flight` with the same freshness rule as `release_stalled_processes()`; marker after done fragment; `isSkippedFragment` checked first; DOM pre-filter; summary strings). Cross-repo contract parity with `iloveimg-wp-compress` is exact (marker, `skipped` key, `{ succeeded, failed, skipped }`); only the summary wording differs, which is not a contract item.

### Critical 🔴 / High 🟠 (blocks merge — introduced by this change)
- None from static review (runtime gap tracked as R1-SC1 / R1-TST1).

### Medium 🟡 / Low 🟢
- R1-CR1 MEDIUM `admin/Ilove_Img_Wm_Process.php:120-126` — a concurrent in-flight request now returns `error=true`, a new error cause for any direct PHP caller of `watermark()` → mention it in the CHANGELOG/release notes.
- R1-CR2 LOW `dev/js/bulk/index.js` (empty-after-filter notice) — notice does not distinguish in-flight vs already-watermarked → accepted by design (YAGNI); no action.
- R1-CR3 LOW `admin/Ilove_Img_Wm_Plugin.php:300-304` — the marker is echoed after the done fragment; if the fragment format ever changes to a wrapper the client injects, the hidden span could land inside a cell → harmless; add a note if the fragment format changes.
- R1-CR4 LOW `dev/js/bulk/index.js` (`var skippedTotal`) — alignment/spacing differs from neighbouring declarations → cosmetic.

### Pre-existing debt (not introduced by this change — does not block)
- R1-CR5 `admin/Ilove_Img_Wm_Process.php` — no atomic per-attachment lock; the in-flight check narrows but doesn't close the race (out of scope per design) — follow-up.
- R1-CR6 `dev/js/common/rowStatus.js` — mixed tabs / 4-space indentation across JS files — follow-up.
- R1-CR7 `openspec/project-map.yaml` — stale — run `/sdd-map-refresh --incremental`.

---

## Security Audit (crombie-security)

Security verdict: CLEAN

### Critical 🔴 / High 🟠 (blocks deploy — introduced by this change)
- None. Guard order nonce → `upload_files` → `absint` id → `edit_post` unchanged (`Ilove_Img_Wm_Plugin.php:278-293`); the skip branch runs after all checks and leaks no extra data; marker is a static literal; notices use `textContent`/`.text()`; no new SQL, deserialization, secrets or dependencies. The probe exits unless `WP_CLI` is defined (`tests/manual/verify-bulk-skip.php:37-39`).

### Medium 🟡 / Low 🟢 / Pre-existing
- R1-SEC1 LOW (pre-existing) `dev/js/bulk/index.js:116,137` — checkbox `id` concatenated into a jQuery attribute selector; values are WP-rendered integers, not exploitable → harden with `parseInt( id, 10 )`.
- R1-SEC2 info (pre-existing) `admin/Ilove_Img_Wm_Plugin.php:276` — `ignore_user_abort( true )` on the AJAX handler; intentional and documented → no action.

---

## Test / Build / Lint (crombie-worker)

| Command | Exit | Result |
|---------|------|--------|
| `vendor/bin/phpstan analyse --memory-limit=-1` | 0 | PASSED — `[OK] No errors` (19 files) |
| `vendor/bin/phpcs -s ./` (full repo) | 2 | FAILED — 1655 auto-fixable violations, all in untracked `.claude/*.js` framework tooling; no project source file listed |
| `vendor/bin/phpcs -s admin/Ilove_Img_Wm_Process.php admin/Ilove_Img_Wm_Plugin.php tests/manual/verify-bulk-skip.php` | 0 | PASSED — no output |
| `php -l` ×3 changed PHP files | 0 | PASSED — no syntax errors |
| `npm run build` | 0 | PASSED — `build-css`, `build-js` finished; `git status --porcelain` identical before/after |
| `wp eval-file tests/manual/verify-bulk-skip.php` | — | NOT RUN — `command -v wp` → not found |

Result: FAILED (full-repo phpcs exit 2). No lint script in `package.json`. Coverage: Not configured.

- R1-TST1 HIGH `tests/manual/verify-bulk-skip.php` — task 3.3 incomplete: the WP-CLI probe has never been executed (no `wp` on PATH; local PHP CLI cannot load WordPress) → run it from Local's "Open site shell" and report output.
- R1-TST2 LOW (pre-existing, outside this change) `.claude/*.js` — full-repo `phpcs -s ./` exits 2 on framework tooling only, so the verify rule "any lint command exits non-zero" trips → exclude `.claude/` in `phpcs.xml` (`<exclude-pattern>`) or scope the gate to plugin sources.

### Area context (area-lint)

No findings (`node .claude/area-lint.js`: 0 areas, 0 findings).

---

## Deviations from Design (context only — not verdict criteria)

- 3.1: the probe isolates options with a process-local `pre_option_iloveimg_options_watermark` filter (sizes emptied, backup forced on) for the whole run instead of `update_option` + restore; only `iloveimg_wm_queue_lock` is snapshotted/restored. Reviewer accepted it as safer (no API call possible even if the guard regresses).

Note: deviations are intentional divergences logged by workers. If reviewer or security flagged
one as a real issue, it appears in their sections above.

---

## Strengths ✅

- Guard placement is correct: before the status-0 write at size validation, which would otherwise clobber a done or in-flight row.
- One predicate shared with the UI's button rendering keeps the server skip set and the client pre-filter consistent by construction.
- Additive change: existing `! $result['error']` callers keep working; the marker is additive.
- Authorization order untouched; the skip result is produced only after nonce and capability checks.
- Existing translation strings preserved for the no-skip case; new strings carry `translators:` comments.
- Carefully designed probe (option isolation, `ilove_img_wm_completed` counter, restore in `finally`) and cross-referenced CONTRACT notes.
- Exact contract parity with the sibling `iloveimg-wp-compress` plugin.

---

## Round 2 (risk acceptance — no code changes, no new runs)

**Round 2 Verdict: FAIL**

Decision (2026-12-21, user): the WP-CLI probe `tests/manual/verify-bulk-skip.php` will **not** be run. The two HIGH findings
are accepted as known risk rather than resolved. Nothing was re-executed in this round; Round 1 results stand.

### Carried findings

| ID | Status |
|----|--------|
| R1-SC1 | ACCEPTED-RISK (not resolved — 9 server-side scenarios remain UNTESTED) |
| R1-TST1 | ACCEPTED-RISK (not resolved — task 3.3 stays `[ ]`) |
| R1-SC2, R1-CR1–CR4, R1-TST2 | OPEN |
| R1-CR5–CR7, R1-SEC1 (pre-existing) | OPEN |

Accepted risk: the server-side guard (`admin/Ilove_Img_Wm_Process.php:112-126`, `:283-303`) — including the "no writes"
guarantee (status, timestamps, file hash, backup record), the in-flight / stale-timeout logic and the invalid-nonce
handler path — is verified only by static review (reviewer APPROVE_WITH_COMMENTS, security CLEAN) and by the manual
browser checklist (3.4). No runtime evidence exists for those scenarios.

Consequence: the verdict stays FAIL per the verify rules, so `sdd-archive` remains blocked for this change. Committing
and opening a PR are not affected. The probe stays in the repo and can be run later (`wp eval-file
tests/manual/verify-bulk-skip.php <attachment-id>`) to resolve both findings in a new round.

---

# Final Verdict

**Verdict: FAIL**

| ID | Severity | Status |
|----|----------|--------|
| R1-SC1 | HIGH | ACCEPTED-RISK |
| R1-TST1 | HIGH | ACCEPTED-RISK |
| R1-SC2 | MEDIUM | OPEN |
| R1-CR1 | MEDIUM | OPEN |
| R1-CR2 | LOW | OPEN |
| R1-CR3 | LOW | OPEN |
| R1-CR4 | LOW | OPEN |
| R1-TST2 | LOW | OPEN |
| R1-CR5 | pre-existing | OPEN |
| R1-CR6 | pre-existing | OPEN |
| R1-CR7 | pre-existing | OPEN |
| R1-SEC1 | LOW (pre-existing) | OPEN |
