# Changelog — iLoveIMG Watermark

## [Unreleased]

### Added
- **The plugin version is now sent to the iLoveIMG API** as the `v` parameter, in the format
  `iloveimg-wp-watermark.<version>` (e.g. `iloveimg-wp-watermark.3.0.0`), on SDK requests, on login/register
  and on the account-data requests. `ilovepdf/iloveimg-php` is patched at install time
  (`patches/iloveimg-php-client-version.patch`, applied by `cweagans/composer-patches`) to add
  `Iloveimg::setClientVersion()`, which is re-set right before each task because the SDK static is shared with sibling iLove plugins.

### Changed
- **Text watermarks are now rendered to a PNG and sent as image elements**, because the
  iLoveIMG API's `type=text` watermark element returns `DamagedFile` for every request
  (proven exhaustively; see `openspec/changes/fix-watermark-php83-processing/watermark-api-finding.md`).
  The plugin now rasterises the configured text locally with PHP/GD (transparent PNG, size 72)
  and submits a `type=image` element — exactly as iloveimg.com's own watermark tool does.
  Confirmed working headlessly.

- **Image watermark uploads bytes instead of a URL** when the overlay image resolves to a
  local file (e.g. LocalWP `*.local` sites where `addFileFromUrl` is blocked). `addFileFromUrl`
  is used only as a fallback for external public URLs.

- **Bundled font cascade added** (`admin/fonts/`): `get_font_file()` tries bundled DejaVu TTFs
  first, then common system paths (Linux DejaVu/Liberation, Windows arial/times/cour, macOS),
  then falls back to GD's built-in bitmapped font so text always renders without a fatal.
  Font binary files are added separately; see `admin/fonts/README.md`.

### Fixed
- **Images now refresh right after a watermark or Restore (IA209875-1562)**: image URLs shown in
  wp-admin carry an `iloveimg_v=<mtime>-<size>` parameter (derived from the file's modification time and
  size), so browsers load the new file instead of a stale cached copy, and the row thumbnail updates in place after an AJAX watermark.
- **The Restore button now works on rows updated in-page**, without reloading the page.
- **Watermarking now accepts versioned image URLs** (with a query string) when resolving the source file.
