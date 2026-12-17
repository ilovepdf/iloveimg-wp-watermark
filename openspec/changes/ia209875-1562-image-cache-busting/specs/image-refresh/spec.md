# Image Refresh Specification

Jira: IA209875-1562

## Purpose

Defines how wp-admin shows the current version of an attachment's image files after the plugin
overwrites them (watermark, auto-watermark on upload, Restore, Restore all). The plugin overwrites
files at the same path, so any URL shown for them must change whenever the file content changes;
otherwise the browser may reuse a stale cached copy.

Scope: wp-admin pages and admin-ajax responses only. Front-end (theme) image URLs are out of scope.

## Requirements

### Requirement: Versioned attachment image URLs in wp-admin

When rendered in wp-admin or in an admin-ajax response, every URL that points to an image file of
an attachment (full size and each intermediate size) MUST include a version parameter derived from
that specific file's last modification. The version MUST change whenever that file is overwritten,
and MUST stay the same while the file is unchanged.

This applies to: the image `src`, every `srcset` candidate, list-table thumbnails (core Media
Library and the plugin's media screens), the Media Library grid and modal data, and the plugin's
per-size detail links.

#### Scenario: URL changes after a watermark

- GIVEN an attachment whose image URLs are rendered in wp-admin with version V1
- WHEN a watermark is applied and its files are overwritten
- THEN the next wp-admin render of those URLs carries a version different from V1

#### Scenario: URL changes after Restore

- GIVEN a watermarked attachment whose image URLs carry version V2
- WHEN the attachment is restored (single Restore or Restore all)
- THEN the next wp-admin render of those URLs carries a version different from V2

#### Scenario: Restore and watermark again (ticket case 3)

- GIVEN an attachment that was watermarked and then restored
- WHEN a new watermark is applied
- THEN the rendered URLs carry a version different from both the restored and the previous
  watermarked versions

#### Scenario: Stable URL while the file is unchanged

- GIVEN an attachment that has not been modified
- WHEN wp-admin renders its image URLs twice
- THEN both renders carry the same version, so the browser can keep using its cache

#### Scenario: Each size has its own version

- GIVEN an attachment whose sizes were written at different times
- WHEN wp-admin renders the URLs of each size
- THEN each URL's version reflects its own file, not another size's file

#### Scenario: Partially written sizes after a failed watermark

- GIVEN a watermark that overwrote some sizes and then failed
- WHEN wp-admin renders the attachment's URLs
- THEN the overwritten sizes carry a new version and the untouched sizes keep their previous version

#### Scenario: Auto-watermark on upload

- GIVEN auto-watermark on upload is enabled
- WHEN an image is uploaded and watermarked in the background
- THEN the URLs rendered after the watermark finishes carry a version different from those
  rendered before it

#### Scenario: srcset stays valid

- GIVEN an image rendered in wp-admin with a versioned `src`
- WHEN its `srcset` is generated
- THEN the `srcset` is still produced (not dropped) and every candidate carries its own file's version

#### Scenario: Missing file

- GIVEN an attachment whose file for a size does not exist on disk
- WHEN wp-admin renders that size's URL
- THEN the URL is rendered without a version parameter and no error or warning is emitted

#### Scenario: Existing query arguments are preserved

- GIVEN an attachment URL that already contains query arguments (e.g. added by another plugin or a CDN)
- WHEN the version parameter is added
- THEN the existing query arguments are kept

#### Scenario: Front end untouched

- GIVEN a public (non-admin) page that renders an attachment
- WHEN the page is generated
- THEN the attachment URLs do not include the plugin's version parameter

### Requirement: Version parameter does not leak information

The version parameter MUST NOT expose filesystem paths or any data other than a value derived from
the file's modification time and size.

#### Scenario: Version value content

- GIVEN any versioned attachment URL rendered by wp-admin
- WHEN the version parameter is inspected
- THEN it has the form `<digits>-<digits>` and contains no path or server information

#### Scenario: Overwrite within the same second

- GIVEN a size file that is overwritten with different content within the same second as its
  previous write (e.g. Restore immediately after a watermark)
- WHEN wp-admin renders that size's URL
- THEN the version differs from the previous one whenever the file size differs

### Requirement: Watermarking accepts versioned source URLs

Watermarking MUST keep working when the attachment's URL or a size URL includes the version
parameter.

#### Scenario: Watermark a previously versioned attachment

- GIVEN an attachment whose rendered URLs carry a version parameter
- WHEN a watermark is applied to it (single, bulk, watermark all, or auto-watermark)
- THEN the watermark completes successfully for every size, exactly as it does without the parameter

### Requirement: Thumbnail refresh after watermark without reload

On the plugin's media screens, when a watermark finishes for an attachment, its row thumbnail MUST
be updated in place to the new image without reloading the page. This MUST hold for every watermark
entry point: single click, status polling, bulk form and "Watermark all".

#### Scenario: Single watermark

- GIVEN the plugin's media list showing an unwatermarked attachment
- WHEN the user clicks Watermark on that row and the operation finishes successfully
- THEN the row thumbnail shows the watermarked image without a page reload

#### Scenario: Status poller completes

- GIVEN a row whose watermark is in progress and being polled
- WHEN polling reports that the watermark finished
- THEN the row thumbnail shows the watermarked image without a page reload

#### Scenario: Bulk and Watermark all

- GIVEN several rows watermarked through the bulk form or "Watermark all"
- WHEN each row finishes
- THEN each finished row's thumbnail shows its watermarked image without a page reload

#### Scenario: Watermark fails

- GIVEN a row being watermarked
- WHEN the operation fails and the files were not overwritten
- THEN the row thumbnail is left unchanged and the existing error display is shown

#### Scenario: Row without a thumbnail

- GIVEN a finished row that has no thumbnail element on screen
- WHEN the watermark completes
- THEN the status update proceeds normally and no script error occurs

### Requirement: Restore shows the original image on the first reload

After Restore or Restore all completes, the page reload that follows MUST show the restored
(original) image on the first load, without further manual reloads.

#### Scenario: Single Restore

- GIVEN a watermarked attachment displayed in wp-admin
- WHEN the user runs Restore and the page reloads
- THEN the restored image is displayed on that first reload

#### Scenario: Restore all

- GIVEN several watermarked attachments displayed in wp-admin
- WHEN the user runs Restore all and the page reloads
- THEN every restored attachment is displayed with its original image on that first reload

### Requirement: Restore button works on AJAX-updated rows

The Restore button MUST respond to clicks on rows whose status cell was re-rendered by AJAX, without
a page reload, while preserving the existing nonce and capability checks.

#### Scenario: Restore after an in-page watermark

- GIVEN a row that was watermarked in-page and whose status cell now shows a Restore button
- WHEN the user clicks Restore
- THEN the restore request is sent and handled exactly as for a Restore button present at page load

#### Scenario: Unauthorized restore

- GIVEN a user without the required capability or with an invalid nonce
- WHEN a restore request is sent
- THEN it is rejected exactly as before this change
