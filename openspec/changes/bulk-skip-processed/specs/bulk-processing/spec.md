# Bulk Processing Specification (watermark)

## Purpose

Defines how the plugin decides whether an image is already watermarked, and how watermark requests, especially the
media-library bulk action, behave for images that are already watermarked or currently being watermarked. Mirrored by
`iloveimg-wp-compress` → `openspec/changes/bulk-skip-processed/specs/bulk-processing/spec.md`.

Definitions used below:
- **Watermarked image**: an attachment whose stored watermark result (`iloveimg_watermark` meta) records at least one
  watermarked size, whatever its current status value. This is the same rule that hides the row's "Watermark" button.
  A result where no size was watermarked does not count.
- **In-flight image**: an attachment whose watermark job is running (not merely queued for retry) and has not exceeded
  the existing processing timeout.

## Requirements

### Requirement: Server refuses to re-watermark a watermarked image

The system MUST NOT start a watermark job for a watermarked image, whatever entry point requested it (bulk action,
"Watermark all", single-row action, auto-watermark on upload or metadata regeneration, or a direct AJAX request). When
it refuses, the system MUST NOT modify the image files, the backup or its record, the watermark status, or the watermark
result.

#### Scenario: Direct request for a watermarked image

- GIVEN an attachment that is a watermarked image
- WHEN an authorized user sends the watermark request for that attachment
- THEN no watermark job MUST be sent to the iLoveIMG API
- AND the attachment's files, backup, status and watermark result MUST be unchanged
- AND the response MUST identify the attachment as skipped because it is already watermarked

#### Scenario: Watermarked image while the processing queue is busy

- GIVEN a watermarked image, while the site-wide processing limit is reached
- WHEN a watermark request is sent for it
- THEN the system MUST skip it
- AND its status MUST NOT be changed to queued

#### Scenario: Watermarked image whose status was reset

- GIVEN a watermarked image whose status value is no longer "watermarked" (for example, after its metadata was regenerated)
- WHEN a watermark request is sent for it, including the automatic one triggered by the regeneration
- THEN the system MUST treat it as a watermarked image and skip it

#### Scenario: Image only compressed by the sibling plugin

- GIVEN an attachment that has a compression result but no watermark result
- WHEN a watermark request is sent for it
- THEN the system MUST watermark it normally

#### Scenario: Restored image can be watermarked again

- GIVEN a watermarked image that the user restored to its original
- WHEN a watermark request is sent for it
- THEN the system MUST watermark it normally, and the result MUST contain a single watermark

### Requirement: Server refuses to start a second job for an in-flight image

The system MUST NOT start a new watermark job for an in-flight image. It SHOULD respond with the in-progress state so
that the client keeps tracking the running job. An image whose job exceeded the processing timeout MUST NOT be treated
as in flight.

#### Scenario: Bulk selection includes an image being watermarked

- GIVEN an attachment whose watermark job is running and within the timeout
- WHEN a watermark request is sent for it
- THEN no additional watermark job MUST be started
- AND the response MUST indicate that the image is still being processed

#### Scenario: Queued image is retried

- GIVEN an attachment queued for retry because the processing limit was reached, with no watermark result
- WHEN a watermark request is sent for it
- THEN the system MUST attempt to watermark it under the normal queue rules

#### Scenario: Result with no watermarked size

- GIVEN an attachment whose stored watermark result records no watermarked size
- WHEN a watermark request is sent for it
- THEN the system MUST NOT skip it as already watermarked

#### Scenario: Stale in-flight image

- GIVEN an attachment marked as in progress whose job exceeded the processing timeout and that has no watermark result
- WHEN a watermark request is sent for it
- THEN the system MUST watermark it normally

### Requirement: Authorization is unchanged

The skip and in-flight checks MUST run only after the existing nonce, `upload_files` and per-attachment `edit_post`
checks. A skipped response MUST NOT be returned to a caller that fails those checks.

#### Scenario: Unauthorized request for a watermarked image

- GIVEN a watermarked image
- WHEN a request with an invalid nonce, or from a user without permission to edit the attachment, is sent
- THEN the system MUST reject it with the existing authorization error
- AND MUST NOT reveal whether the image is watermarked

### Requirement: Bulk action skips watermarked images

When the user runs the "Watermark" bulk action from the media library list view or from the plugin's own media page,
the system MUST watermark only the selected images that are neither watermarked nor in flight, and MUST skip the rest.
The bulk action MUST remain available in the bulk-actions menu.

#### Scenario: Mixed selection

- GIVEN the user selects 3 images without a watermark and 2 watermarked images in the list view
- WHEN the user applies the "Watermark" bulk action
- THEN only the 3 images without a watermark MUST be watermarked
- AND the 2 watermarked images MUST NOT be modified and MUST keep a single watermark
- AND one summary notice MUST report 3 watermarked and 2 skipped

#### Scenario: Only watermarked images selected

- GIVEN the user selects only watermarked images
- WHEN the user applies the "Watermark" bulk action
- THEN no watermark request MUST be processed for them
- AND the page MUST NOT navigate to the "JavaScript required" fallback
- AND an informational notice MUST say that the selected images are already watermarked

#### Scenario: Watermarked image without a backup, then restore

- GIVEN a watermarked image that has no backup (it was watermarked while backups were disabled), and backups are now enabled
- WHEN the user applies the "Watermark" bulk action including it
- THEN it MUST be skipped
- AND no backup MUST be created from the watermarked file

#### Scenario: Selection includes an image changed after the page loaded

- GIVEN the list view shows an image without a watermark, but it was watermarked elsewhere after the page loaded
- WHEN the user applies the "Watermark" bulk action including that image
- THEN the server MUST skip it
- AND the summary MUST count it as skipped, not as watermarked or failed
- AND its row SHOULD show the watermark details

#### Scenario: Selection includes failures

- GIVEN a selection where one image fails to be watermarked and one watermarked image is skipped
- WHEN the bulk action finishes
- THEN the summary notice MUST report the watermarked, skipped and failed counts

#### Scenario: Ineligible or non-image attachments in the selection

- GIVEN the selection includes an attachment that is not a supported image type, or a row that is not eligible
  ("Sign up required" or "Go to settings")
- WHEN the user applies the "Watermark" bulk action
- THEN it MUST NOT be counted as skipped because it is already watermarked

#### Scenario: Plugin's own media page

- GIVEN the user is on the plugin's own media page and selects images
- WHEN the user applies the "Watermark" bulk action
- THEN the same skip rules and summary MUST apply

### Requirement: Bulk UI leaves no stuck rows

After a bulk run, no selected row MUST be left with a disabled action button or a visible spinner because it was
skipped.

#### Scenario: Skipped row after a bulk run

- GIVEN a bulk run that skipped a watermarked image
- WHEN the run finishes
- THEN that row MUST show its watermark details or its previous state, with no spinner

### Requirement: Existing single and "Watermark all" actions do not regress

The single-row "Watermark" action and "Watermark all" MUST keep watermarking images without a watermark as before.

#### Scenario: Single action on an image without a watermark

- GIVEN an image without a watermark
- WHEN the user clicks its "Watermark" button
- THEN it MUST be watermarked and its row MUST show the watermark details

#### Scenario: Watermark all

- GIVEN the plugin's media page lists images without a watermark
- WHEN the user clicks "Watermark all"
- THEN every listed image MUST be watermarked once
- AND no watermarked image MUST be watermarked again
