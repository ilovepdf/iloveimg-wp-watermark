# Archive Report: backup-registry-race

**Archived**: 2026-12-18 | **Branch**: fix/backup-registry-race (WM and CP) | **Final verdict**: PASS

## Shipped
- New `Backup` class in both plugins (`Ilove_Img_Wm_Backup`, `Ilove_Img_Compress_Backup`): one backup record per attachment (post meta) instead of the shared `iloveimg_images_to_restore` option list, created under an atomic per-attachment claim before the first modification.
- Processed marker, collision-free nested backup paths, path-safety checks, verified (md5) restore, in-flight 409 guard.
- Cursor-based, resumable Restore all with per-item errors; Clear backup reports failure; delete cleanup registered on every request.
- Idempotent migration from the legacy list (rollback copy kept), gated on the sibling's schema version; accepted limitation: an old sibling cannot restore new backups (documented in both changelogs).
- Backup meta keys protected via `is_protected_meta`.

## Specs synced
| Domain | Action | Details |
|--------|--------|---------|
| image-backup | Created | 13 requirements (new full spec; covers both WM and CP) |

## Retro
Signals recorded: 16 | baseline-excluded: 0 | malformed: 0

Metrics: verify rounds 5 | outliers 1 (apply, wm-backup-class, 91402 tokens)

| Lesson | Scope | Area | Hits | Status | Pitfall | Check |
|--------|-------|------|------|--------|---------|-------|
| scope.empty-metadata-false | project | — | 3 | candidate | Design assumed attachment metadata regeneration can return a WP_Error; phpstan flags that branch as dead code | When regenerating attachment data treat empty metadata as the failure signal (return false), not is_wp_error |
| scope.error-status-from-data | project | — | 3 | candidate | Design fixed a per-code HTTP status table that drifted from the WP_Error codes added during apply | Store the HTTP status in the WP_Error data and read it in the AJAX handler, defaulting to 500 |

Note: both lessons' hits come from the same deviation mirrored in WM and CP, not from independent recurrences.

### Pending promotion
- scope.empty-metadata-false
- scope.error-status-from-data

## Follow-ups
- Open MEDIUM: R1-SC2 (Restore all partial-failure test), R1-CR2 (existing record with missing file), R1-CR3 (stale legacy IDs in Restore all), R1-CR4 (restore without claim), R1-CR5 (md5 check on backup creation).
- Open LOW: R1-CR7..R1-CR12, R1-SEC2..R1-SEC8, R1-TST1 (see verify-report.md Final Verdict).
- Unproven by accepted risk: migration happy path, compat gate, samebase, Clear backup, attachment deletion, endpoint authorization, backup disabled, button/note rendering. `migrate` / `migrate-gate` probes need a site without a legacy registry.
- Defence in depth for R1-SEC1 (basename ownership check) not added.
- Pre-existing: rrmdir follows symlinks, non-atomic WM queue lock, raw SQL in Process.php, no index.php in uploads/iloveimg-backup/.
