# Verify Report: ia209875-1562-image-cache-busting

## Round 1

**Round 1 Verdict: FAIL**
> The only blocking item is R1-SC1: JS/browser scenarios have no evidence yet (browser checklist
> pending). No CRITICAL/HIGH code or security findings; build and lint pass for the change.

Tasks: 13/13 complete. None incomplete.

---

## Spec Compliance (crombie-reviewer)

The project has no automated test framework. Evidence is the manual WP-CLI probe
(`tests/manual/verify-image-refresh.php`), run by the user on attachment 35:
WATERMARK → RESTORE → WATERMARK → RESTORE, 0 FAIL.

| Requirement | Scenario | Evidence (code / test) | Result |
|-------------|----------|------------------------|--------|
| Versioned URLs | URL changes after a watermark | `Plugin.php:110,123-130`; `Resources.php get_file_version/add_version_to_url` / probe `ver` | COMPLIANT |
| Versioned URLs | URL changes after Restore | same / probe RESTORE #1, #2 | COMPLIANT |
| Versioned URLs | Restore and watermark again (case 3) | same / probe WATERMARK #2 | COMPLIANT |
| Versioned URLs | Stable URL while the file is unchanged | pure function of `stat` / probe INFO-same rows keep version | PARTIAL |
| Versioned URLs | Each size has its own version | URL-based mapping / probe per-size versions | COMPLIANT |
| Versioned URLs | Partially written sizes after a failed watermark | per-file `stat` | UNTESTED |
| Versioned URLs | Auto-watermark on upload | generic filters | UNTESTED |
| Versioned URLs | srcset stays valid | `Plugin.php version_image_srcset` / probe srcset (`full` only) | PARTIAL |
| Versioned URLs | Missing file | `get_file_version` `is_file` guard | UNTESTED |
| Versioned URLs | Existing query args preserved | `add_query_arg` with prefixed key | UNTESTED |
| Versioned URLs | Front end untouched | registered only from `admin_init` (`Plugin.php:91`) | UNTESTED |
| No leak | Version value content | `<mtime>-<size>` / probe regex `^\d+-\d+$` | COMPLIANT |
| No leak | Overwrite within the same second | mtime + size / probe RESTORE #1 `…734-72225` → `…734-56789` | COMPLIANT |
| Versioned source URLs | Watermark a previously versioned attachment | `Process.php:340` / probe, filters registered, disk changed | COMPLIANT |
| Thumbnail refresh | Single / poller / bulk + watermark all | `rowStatus.js applyFragment → refreshRowImages`; fragment `Plugin.php:291,411` / probe checks fragment map only | PARTIAL (JS UNTESTED) |
| Thumbnail refresh | Watermark fails | no span in failure fragment | UNTESTED |
| Thumbnail refresh | Row without a thumbnail | `find('img')` empty → no-op | UNTESTED |
| Restore first reload | Single Restore / Restore all | server versions (probe) + unchanged `location.reload()` | PARTIAL (browser UNTESTED) |
| Restore on AJAX rows | Restore after an in-page watermark | `restoreFile.js:8-10` delegated; button in fragment (probe) | PARTIAL (click UNTESTED) |
| Restore on AJAX rows | Unauthorized restore | no server auth code touched | COMPLIANT by diff |

Compliance summary: 8/20 scenarios compliant (6 partial, 6 untested). Server-side behaviour is
verified by the real probe; the gap is browser/JS runtime evidence.

---

## Code Review (crombie-reviewer)

Reviewer verdict: APPROVE_WITH_COMMENTS. `code-scan.js`: 0 findings in 6 files.

### Critical 🔴 / High 🟠 (introduced by this change)
- None.

### Medium 🟡 / Low 🟢
- R1-CR1 MEDIUM `CHANGELOG.md:30-31` — says `iloveimg_v=<file mtime>`; the version is now `<mtime>-<size>` → update the wording.
- R1-CR2 LOW `admin/Ilove_Img_Wm_Resources.php:~582` — `in_array( '..', preg_split(...) )` would TypeError if `preg_split` returned `false` (cannot happen without `/u`) → `explode` on normalized separators.
- R1-CR3 LOW `admin/Ilove_Img_Wm_Resources.php get_upload_path_from_url` — calls `wp_get_upload_dir()` per URL → per-request static cache only if profiling shows a cost.
- R1-CR4 LOW `tests/manual/verify-image-refresh.php` — final verdict still says "browser-cache staleness RISK" although URLs are versioned → reword.
- R1-CR5 LOW `tasks.md` 1.2 / `design.md` probe + contracts text still say numeric `filemtime` → one-line pointer to the Amendment.

### Pre-existing debt (does not block)
- R1-CR6 `admin/Ilove_Img_Wm_Process.php:~198,219` — status 2 written even when every size was skipped (silent success). Follow-up already listed in design.
- R1-CR7 restore markup reuses `id="_wpnonce"`; `.error`/`.success` paragraphs visible by default (CSS-dependent).

- R1-CR8 PRE-EXISTING (confirmed by user test, 2026-12-16) — auto-watermark never runs on WordPress 7.1+ when client-side media processing is enabled (HTTPS or localhost). Media → Add New and the grid upload through the REST API (`/wp/v2/media` → sideload → finalize); `finalize_item` fires `wp_generate_attachment_metadata` (`wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php:3498`), but `process_attachment` is registered inside `admin_init` (`Plugin.php:84`), which REST requests never fire. Evidence: attachment 38 had no `iloveimg_*` meta; with `wp_client_side_media_processing_enabled` → false (temporary mu-plugin) auto-watermark worked. Not caused by this change → separate ticket (register the hook outside `admin_init`; check `async_watermark` cookie/nonce in REST context and double firing). Likely also affects iloveimg-wp-compress.

---

## Security Audit (crombie-security)

Security verdict: FINDINGS (no CRITICAL/HIGH/MEDIUM introduced).

Checked clean: XSS in the span (`esc_attr( wp_json_encode() )`), JS rewrite (`setAttribute`, values
only from the server map, no `javascript:` possible), version disclosure (no paths), nonce and
capability checks on the done branches and delegated restore binding, no secrets, no ReDoS.

### Medium 🟡 / Low 🟢 / Pre-existing
- R1-SEC1 LOW `admin/Ilove_Img_Wm_Resources.php:570-584` — no `realpath()` containment check; `..`/NUL/encoded traversal already rejected and no practical bypass found → optionally add a realpath-under-basedir check on the write path.
- R1-SEC2 LOW `admin/Ilove_Img_Wm_Process.php:357-369,464-479` — overlay URL (admin-only option) now restricted to uploads; stricter than before. No action.
- R1-SEC3 PRE-EXISTING (notable) `admin/Ilove_Img_Wm_Plugin.php:710-744` `ilove_img_restore` — checks only `wp_verify_nonce( $nonce )` with the default action and no `current_user_can( 'edit_post', $id )`. Any logged-in admin-area user with the generic nonce can restore any attachment in the backup list. This change renders the button in more fragments, slightly raising exposure → separate fix: dedicated nonce action + capability check.
- R1-SEC4 PRE-EXISTING `Plugin.php:325-337` `ilove_img_wm_restore_all` — `foreach` over `json_decode` without a null check (reliability).
- R1-SEC5 PRE-EXISTING `Resources.php:745` — `esc_html` on an attribute value (should be `esc_attr`).

---

## Test / Build / Lint (crombie-worker)

| Command | Exit | Result |
|---------|------|--------|
| `vendor/bin/phpcs -s` (3 admin files + probe) | 0 | 0 errors, 0 warnings |
| `vendor/bin/phpcs -s ./ --report=summary` | 2 | 10006 errors / 2862 warnings, all in untracked `.claude/*.js` (12 files) and pre-existing `tests/manual/verify-watermark-size.php` (5); none in changed files |
| `vendor/bin/phpstan analyse --memory-limit=-1` | 1 | 25 errors = baseline, all `tests/manual/*` and all `WP_CLI` stubs in the probe; 0 in `admin/*`, `dev/js/*` |
| `npm run build` | 0 | css + js built |
| `php -l` (4 changed PHP files) | 0 | no syntax errors (PHP 8.4). PHP 7.4 binary cannot run (`libreadline.so.7` missing): 7.4 lint not done (LOW) |

Result: PASSED for the change (whole-repo failures are pre-existing / out-of-scope tooling).
No automated test command exists (LOW). Coverage: not configured.

- R1-TST1 LOW — phpcs scans the untracked `.claude/` tooling; exclude it in the phpcs config (separate chore).
- R1-TST2 LOW — PHP 7.4 compatibility not linted (environment). Reviewer found no 7.4-incompatible syntax.

### Area context (area-lint)

No findings (0 areas).

---

## Deviations from Design (context only — not verdict criteria)

- 1.1: `get_upload_path_from_url()` also rejects NUL bytes, an empty relative part and backslash `..`.
- 2.1: overlay step 1 requires the uploads base URL as a prefix (was matched anywhere) and rejects `..`; falls back to `attachment_url_to_postid`.
- 2.2: srcset and attachment-for-js filter inputs typed `mixed`.
- 4.1: the probe asserts the Restore button unconditionally after WATERMARK (it aborts when backup is off).
- 6.1: version format `<mtime>-<size>` (spec + design amended after the first probe run).

---

## Strengths ✅

- One URL→path helper removes duplication and fixes the hidden bug that would have made every size silently skip with a versioned `src`.
- Prefixed `iloveimg_v` key: idempotent and never clobbers third-party `v` args.
- `<mtime>-<size>` from one `stat` after `clearstatcache`; the size part was added from a real probe failure and proven in the re-run.
- Refresh inside `applyFragment()` covers every watermark path without per-branch duplication; JSON parse errors are logged.
- Done fragment now matches the page-load rendering; nonce and capability checks untouched; "File URL" stays unversioned.

---

## Open items (findings)

- R1-SC1 HIGH — Browser checklist pending: in-page thumbnail refresh (single, poller, bulk, watermark all), failure, delegated Restore click, Restore first reload, auto-watermark, front end untouched (design.md "Browser checklist" 1-16).
- R1-SC2 MEDIUM — No recorded check for path-mapping edge cases (`..`, NUL, missing file, `?foo=1` preserved, idempotency, https srcset base, `-scaled`, `$attachment_id = 0`, mime icon).

---

## Round 2 (browser checklist + review fixes)

**Round 2 Verdict: PASS**

- orchestrator: the user ran the browser checklist on 2026-12-16 and reported that everything works: in-page thumbnail refresh on the watermark paths, Restore on AJAX-updated rows and first-load restore, restore → watermark again, bulk / watermark all, front end without `iloveimg_v`. Auto-watermark on upload (item 13) was verified with client-side media processing disabled (see R1-CR8).
- Review fixes R1-CR1, R1-CR2, R1-SC2, R1-CR4 done as tasks 7.1–7.3; R1-CR5 addressed by a note in tasks.md.


### Carried findings

| ID | Status |
|----|--------|
| R1-SC1 | RESOLVED (browser checklist: user reports everything works) |
| R1-SC2 | RESOLVED (probe self-checks, attachment 40: 14/14 OK) |
| R1-CR1 | RESOLVED (task 7.1) |
| R1-CR2 | RESOLVED (task 7.2) |
| R1-CR3 | OPEN (LOW, optimization only if profiling shows a cost) |
| R1-CR4 | RESOLVED (task 7.3) |
| R1-CR5 | RESOLVED (note in tasks.md) |
| R1-SEC1 | OPEN (LOW, accepted: no practical bypass found) |
| R1-TST1 | OPEN (LOW, separate chore: exclude `.claude/` from phpcs) |
| R1-TST2 | OPEN (LOW, environment: PHP 7.4 binary cannot run) |

Probe re-run (attachment 40, 1 iteration): 14 self-checks OK; WATERMARK → RESTORE → WATERMARK → RESTORE
0 FAIL; per-size srcset OK; done-fragment URL map and Restore button OK; same-second RESTORE again
covered by the size component (`…320-70871` → `…320-56789`). phpcs clean, phpstan 0 errors in admin/*.

---

# Final Verdict

**Verdict: PASS**

| ID | Severity | Status |
|----|----------|--------|
| R1-CR3 | LOW | OPEN |
| R1-SEC1 | LOW | OPEN |
| R1-TST1 | LOW | OPEN |
| R1-TST2 | LOW | OPEN |

Follow-ups outside this change (separate tickets): R1-CR8 auto-watermark on WP 7.1+ client-side
media processing; R1-SEC3 `ilove_img_restore` missing capability check and dedicated nonce;
restore-all re-watermark bug (exploration.md); mirror in iloveimg-wp-compress.
