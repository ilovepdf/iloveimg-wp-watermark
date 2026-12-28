# Verify Report: backup-registry-race

Scope: `iloveimg-wp-watermark` (WM) and `iloveimg-wp-compress` (CP), both on branch
`fix/backup-registry-race`. Line numbers refer to WM. CP mirrors WM unless stated otherwise.

## Round 1

**Round 1 Verdict: FAIL**
> Reasons:
> - one HIGH code-review finding (R1-CR1, mixed-version restore);
> - one HIGH spec-compliance finding (R1-SC1): none of the spec scenarios has been checked by a test that actually ran.

Tasks: 26/26 complete. Incomplete tasks: None.

Area context: None (`sdd-batch.js --area-files` returned an empty `areaContext`, with no warnings).

---

## Spec Compliance (crombie-reviewer)

The manual test scripts (`tests/manual/verify-backup-registry.php` in both plugins, run with
`wp eval-file`) have **not been run**, because WP-CLI is not installed in this environment. The
Evidence column names the script sub-command that would cover each scenario.

| Requirement | Scenario | Evidence (code / test) | Result |
|-------------|----------|------------------------|--------|
| Original backed up first | First processing creates backup | `Ilove_Img_Wm_Backup.php:135` `ensure_backup`, `:493` `create_backup`; `Process` ~165 / probe `restore`, `claim-check` | UNTESTED |
| Original backed up first | Concurrent jobs, same attachment | `Backup.php:590/625` claim, `:151` double-check, `:143-164` wait/abort / probe `claim-prepare` + `xargs -P10 claim` + `claim-check`, `stale` | UNTESTED |
| Original backed up first | Concurrent jobs, different attachments | per-ID `LOCK_PREFIX . $id` / no probe | UNTESTED |
| Original backed up first | Backup disabled | `Backup.php:118` `is_enabled` → `'disabled'` / no probe | UNTESTED |
| Original backed up first | Existing backup never replaced | `Backup.php:473` `get_existing_state` / no probe | UNTESTED |
| Processed marker | No backup made from a processed file | `Backup.php:176` `mark_processed`, `:188` `is_processed` / probe `processed` | UNTESTED |
| Processed marker | No Restore button, "no original" note | `Resources::render_button_restore` ~727 / no probe | UNTESTED |
| Processed marker | Metadata regeneration does not reset the marker | marker deleted only in `restore` `:276` / no probe | UNTESTED |
| Collision-free storage | Same basename | `Backup.php:500-522` / probe `samebase` | UNTESTED |
| Restore button | Shown only when the backup file exists, whatever the toggle | `Backup.php:212` `get_backup_path` / no probe | UNTESTED |
| Verified restore | Byte-identical; state deleted last; regenerate while the record exists | `Backup.php:237-288` / probe `restore` | UNTESTED |
| Verified restore | Backup file missing | `Backup.php:238-246` / probe `missing` | UNTESTED |
| Verified restore | Copy fails | `Backup.php:257-259` / no probe | UNTESTED |
| Verified restore | Attachment being processed | `Backup.php:557` `is_in_flight`, `:253` (409) / probe `inflight` | UNTESTED |
| Verified restore | Restore does not trigger auto-processing | `has_backup` guard in `process_attachment` / probes `restore`, `restore-all` | UNTESTED |
| Endpoint authorization | User without `edit_post` | `Plugin::ilove_img_restore` ~746-768 / QA only | UNTESTED |
| Path safety | Tampered record | `Backup.php:667` `is_safe_relative_path`, `:687` `resolve_backup_file` / probe `paths` | UNTESTED |
| Restore all | All backups restored, resumable | `Backup.php:299` `get_restorable_ids`, handler + `restoreAllFiles.js` / probe `restore-all` | UNTESTED |
| Restore all | Partial failure | per-ID `failed[]`; cursor skips the failed item / probe never injects a failure | PARTIAL |
| Clear backup | Deletes everything; reports failure | `Backup.php:337` `clear_all`, `clear.js` / no probe | UNTESTED |
| Clear backup | Processed markers kept, no re-backup | `clear_all` does not touch the marker / no probe | UNTESTED |
| Attachment deletion | Removes its backup and claim only | `Backup.php:376` `delete_for_attachment` / no assertion | UNTESTED |
| Migration | Legacy list migrated | `Backup.php:395` `maybe_migrate` / probe `migrate` | UNTESTED |
| Migration | Idempotent | claim + skip when a record exists / probe `migrate` (run twice, one after the other) | UNTESTED |
| Migration | Legacy ID whose file is missing | `Backup.php:424-427` / probe `migrate` (coverage not confirmed) | UNTESTED |
| Compat with an old sibling | Watermark upgraded, Compress not | `Backup.php:443` `sibling_is_legacy`, `:541` append / probe `migrate-gate` covers the gate only; see R1-CR1 | PARTIAL |

Compliance summary: 0/26 scenarios compliant. 24 are UNTESTED and 2 are PARTIAL.

- R1-SC1 HIGH: no scenario has a test that ran and passed. The test scripts exist but were never
  run (no WP-CLI). Several scenarios have no test at all:
  - different attachments in parallel
  - backup disabled
  - reprocessing keeps the backup
  - clear then reprocess
  - delete cleanup
  - endpoint authorization
  - Restore all partial failure
  - Clear failure
  - compat-mode append
  - button and note rendering
  - copy failure and regenerate failure

  → Run both scripts on the Local site
  (`claim-prepare`/`claim`/`claim-check`, `stale`, `processed`, `restore`, `samebase`, `missing`,
  `paths`, `inflight`, `restore-all`, `migrate`, `migrate-gate`, plus CP `claim-cross`). Add
  tests for the gaps, or record them as explicit manual QA steps.
- R1-SC2 MEDIUM: Restore all partial failure: there is no test that injects a failing item.
- R1-SC3 MEDIUM: the old-sibling compat scenario is only partly implemented. This is the same root
  cause as R1-CR1.

---

## Code Review (crombie-reviewer)

Reviewer verdict: BLOCK (only because of R1-CR1; everything else is at APPROVE_WITH_COMMENTS level)

`code-scan.js` on the 8 changed WM source files: 0 findings. The mirror check passed: after
normalising names, the two Backup classes differ only in the sibling name in a docblock and in the
text domain. All shared option/meta/lock keys and timers are identical.

### Critical 🔴 / High 🟠 (blocks merge — introduced by this change)
- R1-CR1 HIGH `admin/Ilove_Img_Wm_Backup.php:500-545` (CP mirror): old-sibling restore fails silently.
  - What the code does: `create_backup()` always writes a nested backup, `iloveimg-backup/<Y>/<m>/<name>`. It also appends the ID to the legacy list when `sibling_is_legacy()` is true.
  - What goes wrong: an old sibling restores from `iloveimg-backup/` + `basename()`. When that file is missing, its `rcopy` silently does nothing, yet it still:
    - reports success;
    - regenerates metadata;
    - clears the status metas;
    - removes the ID from the legacy list.

    The image stays watermarked or compressed.
  - Spec scenario broken: "Watermark upgraded, Compress not → Restore from either plugin returns the original bytes". Orchestrator confirmed this in the source; `design.md:318` assumed it was acceptable.
  - Fix, one of:
    - in compat mode, write a flat `basename` backup and fall back to nested only when that name is taken; or
    - amend the spec, the design and the CHANGELOG upgrade note to accept and document that the old sibling cannot restore new backups, and stop appending to the legacy list so the old plugin offers no broken Restore.

### Medium 🟡 / Low 🟢
- R1-CR2 MEDIUM `Backup.php:473-485`: `get_existing_state()` returns `exists` even when the record's file is missing (or for a legacy ID with no file), so processing goes ahead with no usable backup → check through `get_backup_path()` and re-backup, or at least log it.
- R1-CR3 MEDIUM `Backup.php:215, 243-244`: a legacy ID whose attachment or flat file is gone keeps reporting `backup_missing` on every Restore all until Clear → skip or prune such IDs in `get_restorable_ids`.
- R1-CR4 MEDIUM `Backup.php:253-259`: `restore()` does not take the per-attachment claim, so there is a small race window after the `is_in_flight` check → hold `claim( LOCK_PREFIX . $id )` for the whole restore.
- R1-CR5 MEDIUM `Backup.php:527`: `create_backup` checks only the file size, while the spec says "byte-identical" → compare md5, as restore already does.
- R1-CR6 MEDIUM WM `Plugin.php` ~91, CP ~101: `delete_attachment` is hooked inside `admin_init`, so deletes through REST, CLI or cron leave orphaned backup files → register the hook at bootstrap.
- R1-CR7 LOW `Resources::render_button_restore`: the "Original not available" note also requires `is_enabled()`, so it disappears when backup is turned off. This is a logged deviation, but it is narrower than the spec.
- R1-CR8 LOW `Backup.php:278-285`: restore leaves empty `<subdir>/` folders and does not clear the `*_started` metas.
- R1-CR9 LOW `Backup.php:645`: if a holder outlives its 60 s claim, `release()` could delete the claim of the job that took over.
- R1-CR10 LOW: dead code. `rcopy` (WM `Resources.php:114`, CP `:533`) and `Plugin::get_img_nonce()` / `$img_nonce` have no callers left in either plugin → remove them.
- R1-CR11 LOW `Backup.php:676`: `in_array( '..', preg_split(...) )` would throw a TypeError if `preg_split` returned `false` (unreachable in practice).
- R1-CR12 LOW `CHANGELOG.md`: a blank line inside `### Fixed` splits the list in two.

### Pre-existing debt (not introduced by this change — does not block)
- R1-CR13 `Resources::rrmdir` follows symlinks during recursion — follow-up (also SEC LOW below).
- R1-CR14 the WM queue lock `acquire_queue_lock` uses `add_option`, which is not atomic — a follow-up already listed in the design.
- R1-CR15 the read-modify-write race on the legacy list remains in compat mode — acknowledged in the design.
- R1-CR16 CP can overwrite an in-flight status 1 with status 3, and the cross-plugin checks look only at status 1 — out of scope per the design.

---

## Security Audit (crombie-security)

Security verdict: FINDINGS

### Critical 🔴 / High 🟠 (blocks deploy — introduced by this change)
None.

### Medium 🟡 / Low 🟢 / Pre-existing
- R1-SEC1 MEDIUM `Backup.php:25,32` (CP mirror): a backup record can point at another attachment's backup.
  - Cause: the meta keys `iloveimg_backup` and `iloveimg_processed` have no `_` prefix and are not protected, so a user who can edit an attachment can probably set them as custom fields.
  - Impact: path validation blocks traversal but not a record that points at another attachment's backup. Restore or delete would then:
    - copy someone else's original into the attacker's attachment;
    - delete the victim's backup.

    Setting `iloveimg_processed` by hand also prevents a backup from being made.
  - This was not tested at runtime.
  - Remediation:
    - an `is_protected_meta` filter for both keys, in both plugins;
    - as defence in depth, check that the record's basename matches the attachment's file before copying or deleting.
- R1-SEC2 LOW `Resources.php:79-104` `rrmdir`, now reachable from `clear_all()`: it follows directory symlinks → `unlink()` links instead of descending into them, and refuse to run if the backup folder itself is a symlink.
- R1-SEC3 LOW `Backup.php:215-219, 424-429`: two legacy attachments with the same basename would map to the same flat file (the legacy design had the same collision) → skip such duplicates during migration or document it.
- R1-SEC4 LOW `Backup.php:395-400`: `maybe_migrate()` runs on `admin_init` for any logged-in user → gate it on `manage_options`.
- R1-SEC5 LOW `Plugin.php:749`: single restore uses the shared `iloveimg_watermark_nonce` rather than a nonce for the restore action only. This is mitigated by the `upload_files` + `edit_post` checks → optionally use a dedicated action.
- R1-SEC6 LOW `Backup.php:135-168`: `ensure_backup` waits in a `usleep` loop for up to 10 s, so an authenticated user could tie up PHP workers.
- R1-SEC7 LOW `Backup.php:358-363`: `clear_all` deletes live claim rows, so a job running at that moment could create a second backup → skip claims that are in flight.
- R1-SEC8 LOW `Backup.php:248-257`: `restore()` writes to `get_attached_file()` without checking that the path is inside uploads (the meta is protected, but a check would be consistent).
- Pre-existing:
  - `Process.php:149-151` builds a raw SQL query with an int-cast ID instead of using `prepare()`.
  - `uploads/iloveimg-backup/` has no `index.php` or deny rule.
  - `iloveimg_watermark`, `iloveimg_compress` and `iloveimg_status_*` meta are unprotected.
  - `async_watermark` forwards cookies with `sslverify` false on the loopback request.

Clean areas:
- Every AJAX handler checks a nonce and a capability, and runs IDs and the cursor through `absint`.
- Every raw `$wpdb` query uses `prepare()`.
- The JS inserts server messages only with `.text()`.
- JSON errors are generic and leak no paths.
- No `unserialize`.
- The manual test scripts exit unless `WP_CLI` is defined.

---

## Test / Build / Lint (crombie-worker)

Command (in each repo):
- `vendor/bin/phpstan analyse --memory-limit=-1`
- `vendor/bin/phpcs -s ./ --ignore=.claude/*`
- `npm run build`
- `php -l` (changed PHP files)
- `node --check` (changed JS files)

Result: PASSED

| Check | WM | CP |
|---|---|---|
| phpstan | exit 0, no errors (19 files) | exit 0, no errors (16 files) |
| phpcs (`.claude/` ignored) | exit 0, 0 errors, 0 warnings | exit 0, 0 errors, 0 warnings |
| `npm run build` | exit 0 | exit 0 |
| `php -l` (changed PHP) | clean | clean |
| `node --check` (changed JS) | exit 0 | exit 0 |
| Manual probes (`wp eval-file`) | SKIPPED: WP-CLI not installed | SKIPPED |

- R1-TST1 LOW: plain `phpcs -s ./` exits 2 in both repos. Every violation is in the untracked
  `.claude/` tooling JS, so it is outside this change. If `.claude/` is ever committed, exclude it in `phpcs.xml`.
- No automated test suite exists (see `openspec/config.yaml` `rules.verify`). Coverage: not configured.

### Area context (area-lint)

No findings (`node .claude/area-lint.js`: `areas: []`, `findings: []`).

---

## Deviations from Design (context only — not verdict criteria)

From `apply-progress.md`:
- `regenerate_attachment_data()` returns `false` when the metadata is empty. The `is_wp_error` branch was dropped (phpstan). Both plugins.
- The legacy-list prune, and including legacy IDs in `get_restorable_ids`, apply whenever the legacy option exists. Appending to the list stays compat-mode only.
- `clear_all` removes the folder first. It deletes records, legacy options and claims only after the folder is confirmed gone.
- The stale reclaim deletes the lock row only if it still holds the stale value that was read, then retries `INSERT IGNORE` once.
- Status 1 with no started time counts as stale.
- There are extra `WP_Error` codes. The HTTP status comes from `data['status']` (default 500), so `no_attached_file` returns 400.
- New string: "The backup was deleted.".
- The "Original not available" note also requires `is_enabled()` (flagged as R1-CR7 LOW).
- The test scripts refuse to touch images that already have state unless given `force`. CP `claim-cross` alternates between WM and CP.
- CP registers delete cleanup with `add_action( 'delete_attachment' )`. CP `phpstan.neon` excludes `tests/manual`.

The design's assumption at `design.md:318` ("nested paths are unreadable by old code anyway") is what leads to R1-CR1.

---

## Strengths ✅

- The claim is correct:
  - `INSERT IGNORE` with a direct DB read;
  - the stale-claim delete is conditional, so it can never remove a fresh claim;
  - the double-check runs under the claim;
  - a job that cannot get a backup aborts without modifying the file.
- `ensure_backup` runs before any file change in both plugins, and status and started time are reset when it fails.
- Restore order is correct: copy → md5 verify → regenerate while the record exists → clean up last.
- Restore all is cursor-based, always terminates, and reports errors per item.
- Path safety is layered: validator, `..` check, `realpath` containment and a re-check of the created directory.
- The two mirrored classes diff cleanly and the shared keys are identical. Migration is idempotent, keeps a rollback copy and is gated on the sibling's schema version.
- Endpoint hardening is consistent: nonce → `upload_files` → `absint` → `edit_post`. Errors return structured JSON with the right HTTP statuses.
- Static gates (phpstan, phpcs) are clean in both repos.

---

## Round 2 (after docs-only changes, uncommitted; no code changed)

**Round 2 Verdict: FAIL**

Changes since Round 1:
- spec `Watermark upgraded, Compress not` amended;
- `design.md` compat decision documents the accepted limitation;
- the upgrade notes in WM `CHANGELOG.md` and CP `readme.txt` warn about the older sibling's Restore.

No source code changed, so the Round 1 static gates and the review of the code still apply. The
agents were not re-run.

Manual QA reported by the user (web UI, Local site):
- Compress only → Restore all
- Watermark only → Restore all
- single Restore

Watermark + Compress on the same image → Restore all reverts both, which matches the spec: there is one
shared original per attachment.

Byte-level comparison was not reported. The checks were visual and functional.

### Carried findings

| ID | Status |
|----|--------|
| R1-CR1 | RESOLVED: accepted limitation by user decision; spec, design and both changelogs updated |
| R1-SC3 | RESOLVED: the spec scenario was amended to the accepted behaviour |
| R1-SC1 | OPEN: partly covered by manual QA; see below |
| R1-SC2 | OPEN |
| R1-SEC1 | OPEN |
| R1-CR2 to R1-CR12, R1-SEC2 to R1-SEC8, R1-TST1 | OPEN (unchanged) |

Scenarios now backed by manual QA:
- First processing creates backup (single plugin)
- Restore button shown when a backup exists
- Verified restore (functional, not byte-checked)
- Restore all, all backups

Still with no evidence:
- concurrent jobs on the same attachment (the bug this change fixes)
- concurrent jobs on different attachments
- same basename
- backup missing
- tampered path
- in-flight 409
- endpoint authorization
- Restore all partial failure
- Clear backup
- attachment deletion
- migration from the legacy list, including idempotence and a missing file
- processed marker
- backup disabled

- R2-SC1 HIGH: the core concurrency scenario has never run → run the claim test in the Local site
  shell, which includes WP-CLI:
  `wp eval-file tests/manual/verify-backup-registry.php claim-prepare` →
  `seq 10 | xargs -P10 -I{} wp eval-file tests/manual/verify-backup-registry.php claim` →
  `... claim-check`.
  Also run `restore`, `samebase`, `missing`, `paths`, `inflight`, `migrate` and `migrate-gate` in both
  plugins. Use the usage text in each script's header for the exact arguments.

---

## Round 3 (test evidence, no code changes)

**Round 3 Verdict: FAIL**

The user ran the WM probe `tests/manual/verify-backup-registry.php` via WP-CLI in the Local site shell
on test attachment #68 (user 1, backup toggle on). Every sub-command that ran ended with `== 0 FAIL ==`.

| Probe | Result | Scenarios now COMPLIANT |
|-------|--------|-------------------------|
| `claim-prepare` + `claim` ×10 in parallel + `claim-check` | PASS: exactly 1 `created` and 9 `exists`; 1 record; 1 file; backup sha1 matches the pre-run sha1; attached file untouched; no lock rows left | Concurrent jobs, same attachment; First processing creates backup |
| `stale` | PASS: a 120 s claim is reclaimed; a fresh claim gives `backup_busy` after 10.2 s and is not stolen | Concurrent jobs: abort on wait limit |
| `processed` | PASS: the marker and both legacy metas give `skipped_processed`; control `created` | No backup made from a processed file |
| `restore` | PASS: HTTP 200 and byte-identical restore through the real handler; record, marker, metas and file gone; no auto-dispatch | Verified restore; Restore does not trigger auto-processing |
| `missing` | PASS: 404, state unchanged | Backup file missing |
| `paths` | PASS: `..`, absolute paths, embedded `..` and symlinks all give null / 404, file untouched; valid control resolves | Tampered record |
| `inflight` | PASS: 409 for compress and for watermark in flight, nothing mutated | Attachment being processed |
| `restore-all` (25) | PASS: interrupted first batch, resumed from cursor 0, all 25 byte-identical | Restore all, all backups (resumable) |
| `migrate` | NOT RUN: aborted because the site has a real legacy registry (`iloveimg_images_to_restore` or its `_legacy` copy) | — |
| `migrate-gate` | SKIP: CP is active and defines its schema constant | — |
| CP `claim-prepare` + `claim-cross` ×10 (5 WM, 5 CP in parallel) + `claim-check` | PASS: 1 `created` and 9 `exists`; both plugins took part; 1 record; 1 file; sha1 matches; no lock rows | Concurrent jobs, same attachment (Watermark vs Compress) |
| Real migration on this site (`wp option get`) | PARTIAL: `iloveimg_images_to_restore` was deleted, and `_legacy` keeps the rollback copy (`{"0":52,...,"5":57}`, JSON_FORCE_OBJECT encoding). IDs 52-57 no longer exist as posts (user check), so `maybe_migrate` (`Backup.php:420-427`) correctly logged and skipped them with no record created. The happy path (a legacy ID whose flat file exists → record) is not covered by real data | Legacy ID with missing file: COMPLIANT (real data); Migration from legacy list: PARTIAL |
| `migrate-gate --skip-plugins=iloveimg-wp-compress` | NOT RUN: aborted on the real `_legacy` copy | — |

Compliance: 11/26 scenarios now COMPLIANT, and 1 more (migration happy path) is PARTIAL.

Still without evidence:
- the migration scenarios (legacy list, idempotent, missing file);
- the compat gate;
- same basename;
- concurrent jobs on different attachments;
- backup disabled;
- Clear backup, including keeping the markers;
- attachment deletion;
- endpoint authorization;
- Restore all partial failure;
- the button/note rendering details.

### Carried findings

| ID | Status |
|----|--------|
| R2-SC1 | OPEN (narrowed): concurrency (including WM vs CP), restore and path safety are now proven. The real migration on this site ran and skipped stale IDs correctly; the migration happy path (legacy ID with an existing file → record) is unproven. The compat gate and `samebase` are untested |
| R1-SC2 | OPEN |
| R1-SEC1 | OPEN |
| R1-CR2 to R1-CR12, R1-SEC2 to R1-SEC8, R1-TST1 | OPEN (unchanged) |

---

## Round 4 (risk acceptance, no code changes)

**Round 4 Verdict: PASS**

### Carried findings

| ID | Status |
|----|--------|
| R2-SC1 | RESOLVED: risk accepted by the user (Lucia, 2026-12-18) |
| R1-SC2, R1-SEC1, R1-CR2 to R1-CR12, R1-SEC2 to R1-SEC8, R1-TST1 | OPEN (MEDIUM/LOW, non-blocking) |

R2-SC1 was accepted on this evidence:
- 11/26 scenarios proven by probes, covering the core of the change: same-attachment concurrency including the WM vs CP race, stale claims, the processed marker, byte-identical restore, missing backup, path safety, in-flight 409, resumable Restore all and the legacy ID with a missing file;
- the real migration on this site;
- manual QA of single Restore and Restore all.

These remain unproven, by accepted risk:
- the migration happy path;
- the compat gate;
- `samebase`;
- Clear backup;
- attachment deletion;
- endpoint authorization;
- backup disabled;
- Restore all partial failure;
- button/note rendering.

The `migrate` and `migrate-gate` probes can be run on a site with no legacy registry.

---

## Round 5 (after fixes for R1-SEC1 and R1-CR6, uncommitted)

**Round 5 Verdict: PASS**

Changes (tasks 7.1 and 7.2, the same in both plugins):
- WM `admin/Ilove_Img_Wm_Plugin.php:65,67,861` and CP `admin/Ilove_Img_Compress_Plugin.php:69,71,782`;
- a new Security line in each changelog.

Both Plugin classes are instantiated unconditionally (WM `ilove-img-watermark.php:197`, CP
`ilove-img-compress.php:178`), so both hooks run on every request.

Gates (worker): phpstan, phpcs (`.claude/` ignored) and `php -l` pass in both repos. Orchestrator
inline review of the diff: the filter returns true only for the two `Backup` constants and passes
any other key through unchanged. Each plugin registers `delete_attachment` exactly once, and the
callbacks depend on no admin-only state. The reviewer and security agents were not re-run for this
two-hook change.

### Carried findings

| ID | Status |
|----|--------|
| R1-SEC1 | RESOLVED: the meta keys are protected through `is_protected_meta`. The basename ownership check (defence in depth) was not added |
| R1-CR6 | RESOLVED: delete cleanup is registered on every request |
| Other MEDIUM/LOW | OPEN (unchanged) |

Runtime confirmation: PASS, run by the user from the Local site shell (both keys protected, `delete_attachment` hooked):
`wp eval 'var_dump(is_protected_meta("iloveimg_backup","post"), is_protected_meta("iloveimg_processed","post"), has_action("delete_attachment"));'`

---

# Final Verdict

**Verdict: PASS**

| ID | Severity | Status |
|----|----------|--------|
| R1-SC2 | MEDIUM | OPEN |
| R1-CR2 | MEDIUM | OPEN |
| R1-CR3 | MEDIUM | OPEN |
| R1-CR4 | MEDIUM | OPEN |
| R1-CR5 | MEDIUM | OPEN |
| R1-CR7 | LOW | OPEN |
| R1-CR8 | LOW | OPEN |
| R1-CR9 | LOW | OPEN |
| R1-CR10 | LOW | OPEN |
| R1-CR11 | LOW | OPEN |
| R1-CR12 | LOW | OPEN |
| R1-SEC2 | LOW | OPEN |
| R1-SEC3 | LOW | OPEN |
| R1-SEC4 | LOW | OPEN |
| R1-SEC5 | LOW | OPEN |
| R1-SEC6 | LOW | OPEN |
| R1-SEC7 | LOW | OPEN |
| R1-SEC8 | LOW | OPEN |
| R1-TST1 | LOW | OPEN |
