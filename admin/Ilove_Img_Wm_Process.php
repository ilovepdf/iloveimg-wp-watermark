<?php
namespace Ilove_Img_Wm;

use Iloveimg\Iloveimg;
use Iloveimg\WatermarkImageTask;
use Iloveimg\Exceptions\ExtendedException;
use Iloveimg\Exceptions\UploadException;

/**
 * Class for handling image watermark and processing using the iLoveIMG API.
 *
 * This class is responsible for image watermark and processing tasks
 * using the iLoveIMG API. It provides methods for watermarked images
 * and performing various image-related operations.
 *
 * @since 1.0.0
 */
class Ilove_Img_Wm_Process {

    /**
     * Public project key for iLoveIMG API.
     *
     * @var string $proyect_public The public project key for the iLoveIMG API.
     *
     * @since 1.0.0
     * @access public
     */
    public $proyect_public = '';

    /**
     * Secret key for iLoveIMG API.
     *
     * @var string $secret_key The secret key for the iLoveIMG API.
     *
     * @since 1.0.0
     * @access public
     */
    public $secret_key = '';

    /**
     * Whether this instance currently holds the queue lock.
     *
     * Prevents releasing a lock acquired by a concurrent process ("lock theft")
     * when release_queue_lock() is called on an error path that runs after the
     * lock was never acquired, or after it was already released.
     *
     * @var bool $lock_held
     *
     * @since 3.0.0
     * @access private
     */
    private bool $lock_held = false;

    /**
     * Overlay builder (GD), created on first use.
     *
     * @var Ilove_Img_Wm_Overlay|null $overlay
     *
     * @since 3.0.0
     * @access private
     */
    private ?Ilove_Img_Wm_Overlay $overlay = null;

    /**
     * Gravity values accepted by the iLoveIMG API, indexed by the position stored in the settings.
     *
     * Only the values the API documents are used: it has no `CenterWest`/`CenterEast` (the SDK
     * accepts them, but the API falls back to top-left), so the middle-left and middle-right
     * positions map to `West` and `East`.
     *
     * @var string[] $gravity_map The gravity value for each of the nine selectable positions.
     *
     * @since 3.0.0
     * @access private
     */
    private static $gravity_map = array( 'NorthWest', 'North', 'NorthEast', 'West', 'Center', 'East', 'SouthWest', 'South', 'SouthEast' );

    /**
     * Apply watermark to an image in various sizes.
     *
     * This function takes an image's ID, applies a watermark to it in different sizes, and updates the image's metadata with watermarking status and information.
     * It considers watermarking options and settings from the plugin's configuration.
     *
     * An image that already has at least one watermarked size is not processed again: the result is
     * `array( 'error' => false, 'skipped' => true, 'images' => <current iloveimg_watermark meta> )` and nothing is written.
     * An image whose job is in flight (status 1, started within ILOVE_IMG_WM_PROCESS_TIMEOUT) returns an error result
     * and nothing is written, so the caller attaches to the running job instead of starting a second one.
     *
     * Every size (`full` plus the registered intermediate sizes) gets one outcome in the `iloveimg_watermark` meta:
     * `array( 'watermarked' => 1|null, 'status' => applied|skipped|failed, 'reason' => ''|not_selected|file_missing|shared_file|api_error )`.
     * Sizes that resolve to the same file are sent once; the others are skipped with the `shared_file` reason.
     * A size that fails does not stop the others. When no size was applied (all failed or all skipped) the meta is not
     * written, the status goes back to 0 (the image can be retried) and the result is an error whose `images` key holds
     * the per-size outcomes.
     *
     * @param int $images_id The ID of the image to watermark.
     *
     * @return array|bool|\Exception An array with watermarking information (with `skipped` => true when the image was already watermarked) or false if an error occurs.
     */
    public function watermark( $images_id ) {
        // Set per-pipeline-entry so this plugin's branding wins regardless of which
        // plugin's autoloader registered the shared Iloveimg\Iloveimg class first.
        Iloveimg::setClientVersion( ILOVE_IMG_WM_API_CLIENT_VERSION );

        global $wpdb;

        $images         = array();
        $file_mime_type = get_post_mime_type( $images_id );

        // Processed-marker rollback state. `$was_processed` stays true until this job sets the marker, so the error
        // exits never remove a marker the job did not write. `$file_written` turns true right before any call that may
        // write the image file.
        $was_processed = true;
        $file_written  = false;

        try {

            if ( ! in_array( $file_mime_type, Ilove_Img_Wm_Plugin::$accepted_file_format, true ) ) {
                return array(
                    'error'     => true,
                    'error_msg' => sprintf(
                        /* translators: %d: ID of File */
                        __( 'File %d is not a valid image.', 'iloveimg-watermark' ),
                        $images_id
                    ),
                );
            }

            // Already watermarked: nothing to do. Placed before every status write below so a skip has no side effects.
            if ( Ilove_Img_Wm_Resources::get_sizes_watermarked( $images_id ) > 0 ) {
                return array(
                    'error'   => false,
                    'skipped' => true,
                    'images'  => get_post_meta( $images_id, 'iloveimg_watermark', true ),
                );
            }

            // A job for this image is already running: do not start a second one, and do not touch its status.
            if ( $this->is_job_in_flight( (int) $images_id ) ) {
                return array(
                    'error'     => true,
                    'error_msg' => __( 'This image is already being processed.', 'iloveimg-watermark' ),
                );
            }

            if ( get_option( 'iloveimg_proyect' ) ) {
                $proyect              = explode( '#', get_option( 'iloveimg_proyect' ) );
                $this->proyect_public = $proyect[0];
                $this->secret_key     = $proyect[1];
            } elseif ( get_option( 'iloveimg_account' ) ) {
                $account              = json_decode( get_option( 'iloveimg_account' ), true );
                $this->proyect_public = $account['projects'][0]['public_key'];
                $this->secret_key     = $account['projects'][0]['secret_key'];
            }

            // REQ-C1: Validate watermark configuration before consuming a queue slot.
            $_wm_options = json_decode( get_option( 'iloveimg_options_watermark' ), true );
            $_wm_sizes   = $this->get_configured_sizes( $_wm_options );

            if ( empty( $_wm_sizes ) ) {
                update_post_meta( $images_id, 'iloveimg_status_watermark', 0 );
                return array(
                    'error'     => true,
                    'error_msg' => __( 'No watermark is configured. Set up the watermark in the plugin settings before applying it.', 'iloveimg-watermark' ),
                );
            }

            // REQ-D1: Acquire the atomic queue lock before entering the critical section.
            if ( ! $this->acquire_queue_lock() ) {
                // WF-1: Do not clobber an in-flight status=1; only write status=3 when the row
                // is not already being actively processed. Always stamp the timestamp so that
                // reset_if_stale() treats this queued row as fresh and keeps it at 3,
                // which causes get_status_of_column() to emit the .iloveimg_watermarking div.
                $current_status = (int) get_post_meta( $images_id, 'iloveimg_status_watermark', true );
                if ( 1 !== $current_status ) {
                    update_post_meta( $images_id, 'iloveimg_status_watermark', 3 );
                    update_post_meta( $images_id, 'iloveimg_watermark_started', time() );
                }
                return array(
                    'error'     => true,
                    'error_msg' => __( 'Another image is still being processed. Please try again in a moment.', 'iloveimg-watermark' ),
                );
            }

            // Critical section: release stalled → count → compress-skip → mark status=1.
            $this->release_stalled_processes();

            $files_processing = $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key = 'iloveimg_status_watermark' AND meta_value = 1" ); // phpcs:ignore

            $image_compress_processing = $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key = 'iloveimg_status_compress' AND meta_value = 1 AND post_id =  " . $images_id ); // phpcs:ignore

            if ( $files_processing < (int) apply_filters( 'ilove_img_wm_num_max_files', ILOVE_IMG_WM_NUM_MAX_FILES ) && 0 === (int) $image_compress_processing ) {
                update_post_meta( $images_id, 'iloveimg_status_watermark', 1 ); // status watermark
                update_post_meta( $images_id, 'iloveimg_watermark_started', time() );

                // REQ-D1: Release the lock immediately after status=1 is committed.
                // The slow API work (upload/execute/download) runs outside the critical section.
                $this->release_queue_lock();

                $_sizes = get_intermediate_image_sizes();

                array_unshift( $_sizes, 'full' );

                // The original must be backed up before any byte of the attached file changes.
                // On failure the image is left untouched and the job ends as failed (status 0).
                $backup = Ilove_Img_Wm_Backup::ensure_backup( (int) $images_id );

                if ( is_wp_error( $backup ) ) {
                    update_post_meta( $images_id, 'iloveimg_status_watermark', 0 );
                    delete_post_meta( $images_id, 'iloveimg_watermark_started' );

                    return array(
                        'error'     => true,
                        'error_msg' => $backup->get_error_message(),
                    );
                }

                // Read before the job writes anything: is_processed() also looks at the result metas.
                $was_processed = Ilove_Img_Wm_Backup::is_processed( (int) $images_id );

                // Written whatever the backup toggle says, so a later backup never stores a processed file as the original.
                Ilove_Img_Wm_Backup::mark_processed( (int) $images_id );

                $failed_sizes    = array();
                $first_message   = '';
                $applied_count   = 0;
                $processed_paths = array(); // Absolute path => name of the first size that used it.

                foreach ( $_sizes as $_size ) {

                    // Not selected in the settings: no filesystem or API work.
                    if ( ! in_array( $_size, $_wm_sizes, true ) ) {
                        $images[ $_size ] = $this->build_size_entry( Ilove_Img_Wm_Resources::SIZE_STATUS_SKIPPED, Ilove_Img_Wm_Resources::SIZE_REASON_NOT_SELECTED );
                        continue;
                    }

                    $image = wp_get_attachment_image_src( $images_id, $_size );

                    // REQ-A2: Skip missing or invalid sizes without a fatal.
                    if ( ! is_array( $image ) || empty( $image[0] ) ) {
                        $images[ $_size ] = $this->build_size_entry( Ilove_Img_Wm_Resources::SIZE_STATUS_SKIPPED, Ilove_Img_Wm_Resources::SIZE_REASON_FILE_MISSING );
                        continue;
                    }

                    // WordPress returns the full image URL (not an intermediate file) for a size it did not
                    // generate. Watermarking it would stamp the original again under another size name.
                    if ( 'full' !== $_size && empty( $image[3] ) ) {
                        $images[ $_size ] = $this->build_size_entry( Ilove_Img_Wm_Resources::SIZE_STATUS_SKIPPED, Ilove_Img_Wm_Resources::SIZE_REASON_FILE_MISSING );
                        continue;
                    }

                    // REQ-F2: Resolve the absolute filesystem path using wp_upload_dir(),
                    // which is reliable in async (admin-ajax) context unlike $_SERVER['DOCUMENT_ROOT'].
                    $path_file = $this->resolve_source_path( $image[0] );

                    // REQ-F1: Validate source file before sending to the API.
                    if ( ! $this->is_valid_source_file( $path_file ) ) {
                        $images[ $_size ] = $this->build_size_entry( Ilove_Img_Wm_Resources::SIZE_STATUS_SKIPPED, Ilove_Img_Wm_Resources::SIZE_REASON_FILE_MISSING );
                        continue;
                    }

                    // Several sizes can resolve to the same file (identical dimensions). It is sent once, for the first
                    // size that reaches it; the path is recorded before the call so a failure is not retried for an alias.
                    if ( isset( $processed_paths[ $path_file ] ) ) {
                        $images[ $_size ] = $this->build_size_entry( Ilove_Img_Wm_Resources::SIZE_STATUS_SKIPPED, Ilove_Img_Wm_Resources::SIZE_REASON_SHARED_FILE );
                        continue;
                    }
                    $processed_paths[ $path_file ] = $_size;

                    try {
                        $this->apply_watermark_to_file( $path_file, $_wm_options, $file_written );
                    } catch ( \Throwable $e ) {
                        // The raw error goes to error_log only; the stored outcome and the UI get a generic reason.
                        $message = $this->get_error_message( $e );
                        if ( '' === $first_message ) {
                            $first_message = $message;
                        }
                        $failed_sizes[]   = $_size;
                        $images[ $_size ] = $this->build_size_entry( Ilove_Img_Wm_Resources::SIZE_STATUS_FAILED, Ilove_Img_Wm_Resources::SIZE_REASON_API_ERROR );
                        continue;
                    }

                    $images[ $_size ] = $this->build_size_entry( Ilove_Img_Wm_Resources::SIZE_STATUS_APPLIED );
                    ++$applied_count;
                    do_action( 'ilove_img_wm_completed', $images_id );
                }

                // Nothing was applied: the image was not modified, so it is not marked as watermarked and can be retried.
                if ( 0 === $applied_count ) {
                    // Roll back the marker before releasing the status: a narrow cross-plugin race remains (not solved).
                    $this->rollback_processed_marker( (int) $images_id, $was_processed, $file_written );
                    update_post_meta( $images_id, 'iloveimg_status_watermark', 0 );
                    delete_post_meta( $images_id, 'iloveimg_watermark_started' );

                    if ( $failed_sizes ) {
                        $error_msg = sprintf(
                            /* translators: 1: Comma-separated list of image sizes that failed, 2: Reason of the first failure */
                            __( 'The watermark could not be applied. Failed sizes: %1$s. %2$s', 'iloveimg-watermark' ),
                            implode( ', ', $failed_sizes ),
                            $first_message
                        );
                    } else {
                        $error_msg = __( 'The watermark was not applied: none of the sizes selected in the settings has a file for this image.', 'iloveimg-watermark' );
                    }

                    return array(
                        'error'     => true,
                        'error_msg' => $error_msg,
                        'images'    => $images,
                    );
                }

                update_post_meta( $images_id, 'iloveimg_watermark', $images );
                update_post_meta( $images_id, 'iloveimg_status_watermark', 2 ); // status watermarked
                delete_post_meta( $images_id, 'iloveimg_watermark_started' );

                return array(
                    'error'  => false,
                    'images' => $images,
                );

            } else {
                // Gate not passed: release the lock before deferring to status=3.
                $this->release_queue_lock();

                // WF-2: Do not clobber an in-flight status=1; only write status=3 when the row
                // is not already being actively processed. Always stamp the timestamp so that
                // reset_if_stale() treats this queued row as fresh and keeps it at 3,
                // which causes get_status_of_column() to emit the .iloveimg_watermarking div.
                $current_status = (int) get_post_meta( $images_id, 'iloveimg_status_watermark', true );
                if ( 1 !== $current_status ) {
                    update_post_meta( $images_id, 'iloveimg_status_watermark', 3 ); // status queue
                    update_post_meta( $images_id, 'iloveimg_watermark_started', time() );
                }

                return array(
                    'error'     => true,
                    'error_msg' => __( 'Another image is still being processed. Please try again in a moment.', 'iloveimg-watermark' ),
                );
            }
        } catch ( \Throwable $e ) {
            // Roll back the marker before releasing the status: a narrow cross-plugin race remains (not solved).
            $this->rollback_processed_marker( (int) $images_id, $was_processed, $file_written );
            update_post_meta( $images_id, 'iloveimg_status_watermark', 0 );
            delete_post_meta( $images_id, 'iloveimg_watermark_started' );

            // REQ-D1: Release the queue lock on any failure path so the gate is never permanently locked.
            $this->release_queue_lock();

            return array(
                'error'     => true,
                'error_msg' => $this->get_error_message( $e ),
            );
        }
    }

    /**
     * Send one size file to the watermark service and overwrite it with the result.
     *
     * @param string $path_file    Absolute path of the (valid) source file.
     * @param array  $wm_options   Decoded iloveimg_options_watermark option.
     * @param bool   $file_written Set to true right before the download, the only call that writes the file.
     *
     * @return void
     *
     * @throws \Throwable When the task cannot be built, executed or downloaded; the caller records the size as failed.
     *
     * @since 3.0.0
     */
    private function apply_watermark_to_file( string $path_file, array $wm_options, bool &$file_written ): void {
        $my_task = new WatermarkImageTask( $this->proyect_public, $this->secret_key );
        $my_task->addFile( $path_file );

        if ( isset( $wm_options['iloveimg_field_type'] ) ) {
            $my_task->addElement( $this->get_element_params( $wm_options, $my_task, $this->get_image_width( $path_file ) ) ); // @phpstan-ignore-line
        }

        $my_task->execute();

        $file_written = true;
        $my_task->download( dirname( $path_file ) );
    }

    /**
     * Remove the shared processed marker when this job set it and modified no file.
     *
     * The marker means "the attached file was modified". Leaving it after a job that changed nothing would stop a
     * later successful job from backing up the original. Backups and backup records are never touched.
     *
     * @param int  $images_id     Attachment ID.
     * @param bool $was_processed Whether the image was already processed before this job (true also when the job never set the marker).
     * @param bool $file_written  Whether the job reached a call that may have written the image file.
     *
     * @return void
     *
     * @since 3.0.0
     */
    private function rollback_processed_marker( int $images_id, bool $was_processed, bool $file_written ): void {
        if ( ! $was_processed && ! $file_written ) {
            Ilove_Img_Wm_Backup::unmark_processed( $images_id );
        }
    }

    /**
     * Build the per-size entry stored in the iloveimg_watermark meta.
     *
     * `watermarked` is kept (1 when applied, null otherwise) so previous plugin versions read the same value.
     *
     * @param string $status One of the Ilove_Img_Wm_Resources::SIZE_STATUS_* values.
     * @param string $reason One of the Ilove_Img_Wm_Resources::SIZE_REASON_* values, or '' when applied.
     *
     * @return array{watermarked: int|null, status: string, reason: string}
     *
     * @since 3.0.0
     */
    private function build_size_entry( string $status, string $reason = '' ): array {
        return array(
            'watermarked' => Ilove_Img_Wm_Resources::SIZE_STATUS_APPLIED === $status ? 1 : null,
            'status'      => $status,
            'reason'      => $reason,
        );
    }

    /**
     * Whether a watermark job for this image is currently running.
     *
     * True only for status 1 with a start timestamp younger than ILOVE_IMG_WM_PROCESS_TIMEOUT (the same
     * freshness rule as release_stalled_processes()). Status 3 (deferred, no worker) is not in flight.
     * Read-only: unlike Ilove_Img_Wm_Resources::reset_if_stale() it never resets a stale row.
     *
     * @param int $images_id The ID of the image.
     *
     * @return bool True when a fresh job is running for the image.
     *
     * @since 3.0.0
     */
    private function is_job_in_flight( int $images_id ): bool {
        if ( 1 !== (int) get_post_meta( $images_id, 'iloveimg_status_watermark', true ) ) {
            return false;
        }

        $started = (int) get_post_meta( $images_id, 'iloveimg_watermark_started', true );

        return 0 < $started && ( time() - $started ) < ILOVE_IMG_WM_PROCESS_TIMEOUT;
    }

    /**
     * Return the configured watermark sizes from the plugin options.
     *
     * @param mixed $wm_options The decoded iloveimg_options_watermark option (expected array).
     *
     * @return array The list of configured sizes, or an empty array when options are corrupt or no sizes are set.
     *
     * @since 3.0.0
     */
    private function get_configured_sizes( $wm_options ): array {
        if ( is_array( $wm_options )
            && isset( $wm_options['iloveimg_field_sizes'] )
            && is_array( $wm_options['iloveimg_field_sizes'] )
            && ! empty( $wm_options['iloveimg_field_sizes'] )
        ) {
            return $wm_options['iloveimg_field_sizes'];
        }
        return array();
    }

    /**
     * Attempt to acquire the site-wide watermark queue lock.
     *
     * Uses add_option() as an atomic INSERT — the same technique WordPress core's
     * WP_Upgrader::create_lock() uses. A stale lock older than ILOVE_IMG_WM_PROCESS_TIMEOUT
     * is force-reclaimed and the acquire is retried once.
     *
     * @return bool True when the lock was acquired, false when another process holds it.
     *
     * @since 3.0.0
     */
    private function acquire_queue_lock(): bool {
        $acquired = add_option( 'iloveimg_wm_queue_lock', time(), '', false );
        if ( $acquired ) {
            $this->lock_held = true;
            return true;
        }

        // Lock already exists: reclaim it if the stored timestamp has exceeded the timeout.
        $lock_time = (int) get_option( 'iloveimg_wm_queue_lock' );
        if ( ILOVE_IMG_WM_PROCESS_TIMEOUT <= ( time() - $lock_time ) ) {
            delete_option( 'iloveimg_wm_queue_lock' );
            $acquired        = add_option( 'iloveimg_wm_queue_lock', time(), '', false );
            $this->lock_held = $acquired;
            return $acquired;
        }

        return false;
    }

    /**
     * Release the site-wide watermark queue lock.
     *
     * @return void
     *
     * @since 3.0.0
     */
    private function release_queue_lock(): void {
        if ( $this->lock_held ) {
            delete_option( 'iloveimg_wm_queue_lock' );
            $this->lock_held = false;
        }
    }

    /**
     * Resolve an attachment image URL to an absolute filesystem path.
     *
     * Uses the uploads dir, which is correct in both sync and async (admin-ajax)
     * contexts, unlike $_SERVER['DOCUMENT_ROOT'] which may be absent in async requests.
     * The scheme, query string (e.g. the ?iloveimg_v= version), fragment and
     * percent-encoding are ignored.
     *
     * @param string $image_url The public URL of the attachment image.
     *
     * @return string The absolute filesystem path, or an empty string when the URL is outside the uploads directory.
     *
     * @since 3.0.0
     */
    private function resolve_source_path( string $image_url ): string {
        return Ilove_Img_Wm_Resources::get_upload_path_from_url( $image_url );
    }

    /**
     * Resolve the saved watermark image URL to a file in the uploads folder.
     *
     * The URL is typed or picked in the settings, so it can differ from the uploads URL in ways
     * that don't change the file: http vs https, a query string, percent-encoding, or a size
     * variant (-300x200). When no file is found the caller would have to hand the URL to the
     * iLoveIMG API, which cannot reach a private site (e.g. *.local), so try hard to find it.
     *
     * @param string $image_url The saved watermark image URL.
     *
     * @return string The absolute filesystem path, or an empty string when no local file matches.
     *
     * @since 3.0.0
     */
    private function resolve_overlay_path( string $image_url ): string {

        // 1. Same URL in uploads, ignoring scheme, query string, fragment and percent-encoding.
        $path = $this->resolve_source_path( $image_url );
        if ( $this->is_valid_source_file( $path ) ) {
            return $path;
        }

        // 2. Ask WordPress which attachment owns the URL (also handles size variants).
        $attachment_id = attachment_url_to_postid( $image_url );
        $file          = $attachment_id ? get_attached_file( $attachment_id ) : false;

        return ( is_string( $file ) && $this->is_valid_source_file( $file ) ) ? $file : '';
    }

    /**
     * Validate that a resolved source path points to a usable file.
     *
     * @param string $path The absolute filesystem path to validate.
     *
     * @return bool True when the path is absolute, the file exists, and is non-empty.
     *
     * @since 3.0.0
     */
    private function is_valid_source_file( string $path ): bool {
        return '' !== $path
            && path_is_absolute( $path )
            && file_exists( $path )
            && 0 < filesize( $path );
    }

    /**
     * Build the validated watermark element sent to the iLoveIMG API.
     *
     * WHY type=image always:
     * The iLoveIMG developer API's `watermarkimage` tool returns `DamagedFile` for every
     * `type=text` element (proven exhaustively — see
     * openspec/changes/fix-watermark-php83-processing/watermark-api-finding.md), while
     * `type=image` and `compressimage` succeed on the same file.
     *
     * iloveimg.com's own watermark tool never sends `type=text` to the API: it rasterises
     * the text client-side to a transparent PNG and submits a `type=image` element. We
     * mirror that behaviour here — text mode renders the overlay with PHP's GD extension
     * (standard in every WordPress environment), uploads it, and returns a type=image
     * element identical in structure to image mode.
     *
     * WHY size, rotation and opacity are baked into the overlay: the API ignores them on
     * `type=image` elements, so Ilove_Img_Wm_Overlay applies them to the pixels before upload.
     * Position (gravity) and mosaic are honoured by the API and stay element parameters.
     *
     * IMAGE mode: the configured overlay image is loaded from the local uploads folder when it
     * resolves to a local file (fix for *.local/LocalWP where addFileFromUrl is blocked) or
     * fetched from its public URL, styled, and uploaded as bytes. If it cannot be loaded or
     * decoded, the original is uploaded unchanged (addFile() / addFileFromUrl()).
     *
     * TEXT mode: the text is rasterised to a transparent PNG, styled, and uploaded as bytes.
     *
     * @param array              $options    The decoded 'iloveimg_options_watermark' option.
     * @param WatermarkImageTask $my_task    The task the element belongs to.
     * @param int                $base_width Width in pixels of the image being watermarked (0 = unknown, size is left to the overlay).
     *
     * @throws \RuntimeException When image mode is selected without a usable image URL.
     *
     * @return array The element parameters (always type=image).
     *
     * @since 3.0.0
     */
    private function get_element_params( $options, $my_task, int $base_width = 0 ) {

        $overlay  = $this->get_overlay();
        $scale    = $this->get_int_option( $options, 'iloveimg_field_scale', 33, 1, 100 );
        $rotation = $this->get_int_option( $options, 'iloveimg_field_rotation', 0, 0, 359 );
        $opacity  = $this->get_int_option( $options, 'iloveimg_field_opacity', 100, 1, 100 );

        // Build the common geometry — always present on a type=image element.
        $params = array(
            'type'                          => 'image',
            'width_percent'                 => $scale,
            'rotation'                      => $rotation,
            'gravity'                       => $this->get_gravity( $options ),
            'mosaic'                        => ! empty( $options['iloveimg_field_mosaic'] ),
            'vertical_adjustment_percent'   => 2,
            'horizontal_adjustment_percent' => 2,
        );

        $wm_type      = isset( $options['iloveimg_field_type'] ) ? (string) $options['iloveimg_field_type'] : '';
        $file         = null;
        $target_width = 0 < $base_width ? max( 1, (int) round( $base_width * $scale / 100 ) ) : 0; // 0 = unknown: keep the native size.

        if ( 'text' === $wm_type ) {
            // TEXT mode: the API's native type=text element returns DamagedFile for every request
            // (see openspec/changes/fix-watermark-php83-processing/watermark-api-finding.md).
            // The text is drawn at the target width so small stamps stay crisp instead of being shrunk.
            $png = $this->style_overlay( $overlay, $overlay->render_text( $options, $target_width ), $params, $target_width, $opacity );
        } else {
            // IMAGE mode: validate the overlay URL first.
            $image_url = isset( $options['iloveimg_field_image'] ) ? trim( (string) $options['iloveimg_field_image'] ) : '';

            // The API fetches this URL, not WordPress, so validate its shape rather than
            // resolving the host: wp_http_validate_url() would reject valid remote images.
            $has_valid_scheme = in_array( wp_parse_url( $image_url, PHP_URL_SCHEME ), array( 'http', 'https' ), true );

            if ( '' === $image_url || ! filter_var( $image_url, FILTER_VALIDATE_URL ) || ! $has_valid_scheme ) {
                throw new \RuntimeException( esc_html__( 'Select a valid watermark image in the plugin settings.', 'iloveimg-watermark' ) );
            }

            // REQ-2: Upload as bytes when the URL resolves to a local file (fixes *.local).
            $local_path = $this->resolve_overlay_path( $image_url );
            $is_local   = '' !== $local_path;
            $image      = $overlay->load_image( $is_local ? $local_path : $image_url, $is_local );
            $png        = null;

            if ( null !== $image ) {
                try {
                    $png = $this->style_overlay( $overlay, $image, $params, $target_width, $opacity );
                } catch ( \RuntimeException $e ) {
                    $png = null; // Could not write the styled PNG: fall back to the original below.
                }
            }

            // Unstyled fallback: the overlay could not be loaded, decoded or saved.
            if ( null === $png ) {
                $file = $is_local ? $my_task->addFile( $local_path ) : $this->upload_overlay_url( $my_task, $image_url );
            }
        }

        if ( null === $file ) {
            $file = $this->upload_temp_png( $my_task, $png );
        }

        $params['server_filename'] = $file->getServerFilename();

        return $params;
    }

    /**
     * Apply the configured size, rotation and opacity to an overlay and save it as a temp PNG.
     *
     * Rotation is baked only when GD can do it; in that case the element's own `rotation` is
     * zeroed in $params so the API doesn't rotate a second time.
     *
     * When rotation is baked the styled image's bounding box changes shape (a portrait image
     * becomes landscape and vice versa). The iLoveIMG API sizes a type=image overlay so its
     * bounding-box WIDTH equals width_percent% of the target image width, so after baking we
     * compensate width_percent to keep the overlay's LONG edge at the intended percentage
     * regardless of the rotation angle.
     *
     * @param Ilove_Img_Wm_Overlay $overlay      The overlay builder.
     * @param \GdImage             $img          The unstyled overlay (consumed).
     * @param array                $params       The element parameters (rotation is zeroed when baked;
     *                                           width_percent is compensated for the baked bounding box).
     * @param int                  $target_width Width in pixels to scale the overlay to (0 = keep its current size).
     * @param int                  $opacity      Opacity from 1 to 100.
     *
     * @throws \RuntimeException When the PNG cannot be written.
     *
     * @return string Absolute path to the temp PNG; the caller must delete it.
     *
     * @since 3.0.0
     */
    private function style_overlay( Ilove_Img_Wm_Overlay $overlay, \GdImage $img, array &$params, int $target_width, int $opacity ): string {
        $bake_rotation = $overlay->can_rotate();

        $styled = $overlay->style( $img, $target_width, $bake_rotation ? $params['rotation'] : 0, $opacity );

        // The iLoveIMG API sizes the overlay so its bounding-box WIDTH equals width_percent% of the image
        // width. Rotation is baked into the overlay here, which changes that bounding box's aspect ratio, so
        // compensate width_percent against the baked dims to keep the overlay's LONG edge at the intended
        // percentage of the image width at any rotation angle (upright or rotated).
        $bbox_w                  = imagesx( $styled );
        $bbox_h                  = imagesy( $styled );
        $params['width_percent'] = max( 1, (int) round( $params['width_percent'] * $bbox_w / max( $bbox_w, $bbox_h ) ) );

        $png = $overlay->save_png( $styled );

        if ( $bake_rotation ) {
            $params['rotation'] = 0; // Already applied to the pixels; don't rotate twice.
        }

        return $png;
    }

    /**
     * Ask the iLoveIMG API to download the watermark image from its URL.
     *
     * Last resort when the image isn't a local file and couldn't be fetched by WordPress. The API
     * can only fetch public URLs, so on a private site (e.g. *.local) its generic "not a valid URL"
     * rejection is turned into a message that says what to do.
     *
     * @param WatermarkImageTask $my_task   The task to upload to.
     * @param string             $image_url The watermark image URL.
     *
     * @throws \RuntimeException When the API cannot download the URL.
     *
     * @return \Iloveimg\File The uploaded file.
     *
     * @since 3.0.0
     */
    private function upload_overlay_url( $my_task, string $image_url ) {
        try {
            return $my_task->addFileFromUrl( $image_url );
        } catch ( UploadException $e ) {
            error_log( 'iLoveIMG watermark: the API could not download the watermark image URL (' . $image_url . '): ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            throw new \RuntimeException( esc_html__( 'The watermark image could not be read from this site, and the iLoveIMG API cannot download it from its URL (the site may not be publicly reachable). Select the watermark image again in the plugin settings.', 'iloveimg-watermark' ), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $e is the previous exception object, not output.
        }
    }

    /**
     * Upload a temp PNG to the task and delete it, even when the upload throws.
     *
     * @param WatermarkImageTask $my_task The task to upload to.
     * @param string             $png     Absolute path of the temp PNG.
     *
     * @return \Iloveimg\File The uploaded file.
     *
     * @since 3.0.0
     */
    private function upload_temp_png( $my_task, string $png ) {
        try {
            return $my_task->addFile( $png );
        } finally {
            wp_delete_file( $png );
        }
    }

    /**
     * Lazily create the overlay builder.
     *
     * @return Ilove_Img_Wm_Overlay
     *
     * @since 3.0.0
     */
    private function get_overlay(): Ilove_Img_Wm_Overlay {
        if ( null === $this->overlay ) {
            $this->overlay = new Ilove_Img_Wm_Overlay();
        }

        return $this->overlay;
    }

    /**
     * Read an image's width in pixels.
     *
     * @param string $path Absolute path of the image.
     *
     * @return int The width, or 0 when it cannot be read.
     *
     * @since 3.0.0
     */
    private function get_image_width( string $path ): int {
        $size = wp_getimagesize( $path );

        return is_array( $size ) ? (int) $size[0] : 0;
    }

    /**
     * Read a numeric setting, clamped to the range the API accepts.
     *
     * @param array  $options       The decoded settings.
     * @param string $key           The setting to read.
     * @param int    $default_value Returned when the setting is missing, empty or not numeric.
     * @param int    $min           The lowest accepted value.
     * @param int    $max           The highest accepted value.
     *
     * @return int The validated value.
     *
     * @since 3.0.0
     */
    private function get_int_option( $options, $key, $default_value, $min, $max ) {

        if ( ! isset( $options[ $key ] ) || '' === $options[ $key ] || ! is_numeric( $options[ $key ] ) ) {
            return $default_value;
        }

        return max( $min, min( $max, (int) $options[ $key ] ) );
    }

    /**
     * Translate the stored position into a gravity value the API accepts.
     *
     * @param array $options The decoded settings.
     *
     * @return string The gravity value.
     *
     * @since 3.0.0
     */
    private function get_gravity( $options ) {

        $index = isset( $options['iloveimg_field_position'] ) ? (int) $options['iloveimg_field_position'] - 1 : -1;

        return isset( self::$gravity_map[ $index ] ) ? self::$gravity_map[ $index ] : 'Center';
    }

    /**
     * Turn a failure into a message that says what actually went wrong.
     *
     * Raw API error tokens and per-file getErrors() detail are written to error_log only;
     * the user-facing message is always a neutral, actionable string (REQ-E1/E3).
     *
     * @param \Throwable $e The failure.
     *
     * @return string The message shown to the user.
     *
     * @since 3.0.0
     */
    private function get_error_message( \Throwable $e ): string {

        $api_details = '';

        if ( $e instanceof ExtendedException ) {
            foreach ( (array) $e->getErrors() as $error ) {
                if ( is_object( $error ) && isset( $error->error ) ) {
                    $api_details .= ' ' . $error->error;
                }
            }
        }

        error_log( // phpcs:ignore
            sprintf(
                'iLoveIMG watermark error: %s [%s] %s%s',
                get_class( $e ),
                $e->getCode(),
                $e->getMessage(),
                $api_details
            )
        );

        if ( 401 === $e->getCode() ) {
            return __( 'Check your plugin credentials. If you deleted a project in your iLoveAPI account, try switching projects to correctly store your API keys.', 'iloveimg-watermark' );
        }

        if ( $e instanceof \RuntimeException ) {
            return $e->getMessage();
        }

        // REQ-E1/E3: Return a neutral message for API errors; raw tokens stay in error_log only.
        return __( 'This image could not be watermarked. Please try again; if it keeps happening, re-upload the image.', 'iloveimg-watermark' );
    }

    /**
     * Return attachments stuck in the "processing" state to the idle state.
     *
     * A fatal error between marking an attachment as processing and finishing it leaves the
     * status at 1 forever. Because the queue gate counts those rows site-wide and
     * ILOVE_IMG_WM_NUM_MAX_FILES is small, a couple of orphans would otherwise block every
     * later request without ever reaching the API.
     *
     * @return void
     *
     * @since 3.0.0
     */
    private function release_stalled_processes() {

        global $wpdb;

        $stalled = $wpdb->get_col( "SELECT post_id FROM $wpdb->postmeta WHERE meta_key = 'iloveimg_status_watermark' AND meta_value = 1" ); // phpcs:ignore

        foreach ( $stalled as $post_id ) {
            $started = (int) get_post_meta( $post_id, 'iloveimg_watermark_started', true );

            if ( $started && ( time() - $started ) < ILOVE_IMG_WM_PROCESS_TIMEOUT ) {
                continue;
            }

            update_post_meta( $post_id, 'iloveimg_status_watermark', 0 );
            delete_post_meta( $post_id, 'iloveimg_watermark_started' );
        }
    }
}
