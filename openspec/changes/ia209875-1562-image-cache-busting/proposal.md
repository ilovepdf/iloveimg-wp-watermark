# Proposal: Show the current image right after a watermark or Restore

Jira: IA209875-1562

## Intent

After a watermark is applied or an image is restored, wp-admin keeps showing the previous version
of the image for minutes or across several reloads. The operation itself works: the file on disk
and the HTTP response are already correct. The cause is that the file is overwritten **at the same
URL** while the server sends no `Cache-Control`/`Expires` headers, so the browser reuses its cached
copy through heuristic caching. See `exploration.md`.

Users must see the real state of the image as soon as the operation finishes, without waiting and
without manual reloads.

## Scope

### In Scope
- **Versioned image URLs:** attachment image URLs carry a version parameter that changes every time
  the file is overwritten. That covers watermark (manual, bulk, auto-on-upload), restore, restore-all
  and partially written sizes after a watermark failure. The version must apply to every URL WordPress
  renders in wp-admin for the attachment: `src`, `srcset`, list-table thumbnails, the Media Library
  grid/modal, and the plugin's per-size detail links.
- **Thumbnail refresh after watermark:** when a watermark finishes on the plugin's media screens
  (single click, status poller, bulk form, "watermark all"), the row thumbnail is refreshed in place
  without a page reload.
- **Restore and restore-all:** after a reload, these flows show the restored image, because the
  reloaded page renders new versioned URLs.
- **Restore button binding:** the restore button keeps working on rows whose status cell was
  re-rendered by AJAX. It uses delegated binding, like the watermark button.
- **Probe update:** update `tests/manual/verify-image-refresh.php` so it checks that the URL version
  changes after each step.

### Out of Scope
- **Server `Cache-Control` headers for `uploads/`:** these belong to each site's web server
  configuration, not to the plugin.
- **Mirroring the fix in `iloveimg-wp-compress`:** it likely has the same bug (not verified). It is
  not needed for this change to be correct; we will recommend a separate sibling change.
- **Defensive `Iloveimg::setClientVersion( null )` before each watermark task:** this is a regression
  unrelated to the ticket, so it gets its own change.
- **Refactoring the duplicated bulk UI** (`bulk/index.js` vs `watermarkAll`): it is touched only
  where needed.
- **Front-end (theme) image URLs:** decided out of scope (2026-12-16). The ticket only describes
  wp-admin; versioning applies to wp-admin and admin-ajax requests only.

## Approach

1. **Version source:** derive the version from the overwritten file itself (`filemtime()` of each
   size file). Every write path (SDK download, `copy()` in restore, core regeneration) already updates
   it, so no new state is needed and partial failures are covered too. This follows the existing
   `filemtime()` versioning of the plugin's own assets. Decided (2026-12-16): `filemtime()` is
   accepted; its one-second resolution is not a practical problem because each API round-trip
   takes several seconds. No monotonic meta.
2. **Injection point:** core attachment URL filters (image src, srcset and the JS attachment
   payload), registered in one place. Because AJAX fragments are rendered at request time, they
   inherit the versioned URLs automatically.
3. **Client:** after a watermark completes, a single helper in the shared `rowStatus.js` seam
   replaces the row thumbnail `src` with the new versioned URL. Every watermark path (single, poller,
   bulk, watermark-all) calls it. Restore flows keep their reload, which now loads the new URLs.
4. **Restore binding:** switch the restore button to delegated binding.

## Constraints

- Follow existing patterns:
  - hooks registered from `Ilove_Img_Wm_Plugin`;
  - `filemtime()` versioning;
  - the shared `dev/js/common/rowStatus.js` seam;
  - delegated jQuery binding.
- No new runtime dependencies. JS changes require `npm run build`, and `assets/` is gitignored.
- Preserve every existing nonce and capability check. The version parameter must never expose
  filesystem paths.
- Image URLs with `?v=` must keep working for `resolve_source_path()`. It already strips query
  strings.
- PHP 7.4+ through 8.4 compatibility, the same as the rest of the plugin.
- Mirroring in `iloveimg-wp-compress` is **not required**. The fix is self-contained; a sibling
  change is recommended separately.

## Affected Areas

| Area / Module | Impact | Description |
|---------------|--------|-------------|
| `admin` (plugin hooks / resources) | Modified | Register attachment URL versioning filters; restore flows rely on them |
| `dev/js` (row status, watermark, bulk, backup) | Modified | Refresh the row thumbnail after a watermark; delegated restore binding |
| `tests/manual` | Modified | Probe asserts that the URL version changes |

## Risks

| Risk | Likelihood | Mitigation |
|------|------------|------------|
| `srcset` candidates stay unversioned while `src` is versioned | Med | Filter srcset explicitly; verify in design |
| Watermark and restore within the same second produce the same `filemtime` | Low | API round-trips take seconds; design falls back to a monotonic meta if needed |
| One extra `stat` per rendered image | Low | Admin screens only; PHP stat cache; revisit if front end is added |
| A watermark path misses the thumbnail refresh (there are 4 entry points) | Med | Single helper in `rowStatus.js`, called from every done branch; manual check per path |
| Third-party plugins or CDNs that rewrite attachment URLs | Low | Append the parameter with `add_query_arg()`; existing query args are preserved |

## Rollback Plan

The changes are additive. Revert the commit and rebuild assets (`npm run build`). URLs go back to
having no version parameter. No data, options or meta are written, so there is nothing to migrate or
clean up. If design picks the meta option instead, the meta is harmless when left behind and can be
deleted with a single `delete_post_meta_by_key()`.

## Dependencies

- None external. Requires a local `npm run build` to test the JS changes.

## Success Criteria

- [ ] After a watermark (single, bulk, watermark-all, auto on upload), the thumbnail and the size links in wp-admin show the watermarked image with no manual reload.
- [ ] After Restore or Restore all, the reloaded page shows the original image on the first load.
- [ ] Restore → watermark again (ticket case 3) shows the new watermark immediately.
- [ ] The restore button works on rows that were updated by AJAX.
- [ ] `verify-image-refresh.php` reports that the URL version changes on every step, with disk and HTTP still fresh.
- [ ] Watermarking still works when the source URL carries `?v=`.
