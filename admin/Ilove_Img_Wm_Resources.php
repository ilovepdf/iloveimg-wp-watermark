<?php
namespace Ilove_Img_Wm;

use WP_Query;
/**
 * Utility class for managing resources and functionality related to image watermark.
 *
 * This class serves as a utility for managing various resources and functionality
 * associated with image watermark within the iLoveIMG plugin. It includes methods
 * for handling image watermark resources, status, and related operations.
 *
 * @since 1.0.0
 */
class Ilove_Img_Wm_Resources {

    /**
     * Query arg that carries the file version (<mtime>-<size>) on image URLs rendered in wp-admin.
     *
     * The plugin overwrites images in place, so the URL must change for browsers to fetch the
     * new bytes. Prefixed so it can never replace a third-party "v" argument.
     *
     * @since 3.0.0
     * @var string
     */
    const IMAGE_VERSION_ARG = 'iloveimg_v';

    /**
     * Get an array of image size options for image type selection.
     *
     * This method retrieves an array of image size options to be used for image type selection
     * in the settings. It includes options for the original image as well as available image sizes.
     *
     * @return array An array of image size options.
     *
     * @since 1.0.0
     */
    public static function get_type_images() {
        global $_wp_additional_image_sizes;

        $sizes  = array();
        $width  = '';
        $height = '';

        $sizes[] = array(
            'field_id' => 'full',
            'type'     => 'checkbox',
            'label'    => _x( 'Original', 'input checkbox', 'iloveimg-watermark' ),
            'default'  => true,
        );

        foreach ( get_intermediate_image_sizes() as $_size ) {
            if ( in_array( $_size, array( 'thumbnail', 'medium', 'medium_large', 'large' ), true ) ) {
                $width  = get_option( "{$_size}_size_w" );
                $height = get_option( "{$_size}_size_h" );

            } elseif ( isset( $_wp_additional_image_sizes[ $_size ] ) ) {
                $width  = $_wp_additional_image_sizes[ $_size ]['width'];
                $height = $_wp_additional_image_sizes[ $_size ]['height'];
            }

            $sizes[] = array(
                'field_id' => $_size,
                'type'     => 'checkbox',
                'label'    => $_size . ' (' . ( ( '0' === $width ) ? '?' : $width ) . 'x' . ( ( '0' === $height ) ? '?' : $height ) . ')',
                'default'  => true,
            );
        }

        return $sizes;
    }

    /**
     * Recursively remove a directory and its contents.
     *
     * This method recursively deletes the specified directory and all its contents, including files and subdirectories.
     *
     * @param string $dir The path to the directory to be removed.
     */
    public static function rrmdir( $dir ) {

        if ( ! WP_Filesystem() ) {
			return new \WP_Error(
				'Unable Filesystem',
				esc_html__( 'Filesystem connection failed.', 'iloveimg-watermark' )
			);
		}

        global $wp_filesystem;

        if ( is_dir( $dir ) ) {
            $files = scandir( $dir );

            foreach ( $files as $file ) {
				if ( '.' !== $file && '..' !== $file ) {
					self::rrmdir( "$dir/$file" );
				}
            }

            $wp_filesystem->rmdir( $dir );

        } elseif ( file_exists( $dir ) ) {
			wp_delete_file( $dir );
        }
    }

    /**
     * Recursively copy a directory and its contents to a destination directory.
     *
     * This method recursively copies the contents of the source directory to the destination directory, including files and subdirectories.
     *
     * @param string $src The source directory to be copied.
     * @param string $dst The destination directory where the contents will be copied to.
     */
    public static function rcopy( $src, $dst ) {

        if ( ! WP_Filesystem() ) {
			return new \WP_Error(
				'Unable Filesystem',
				esc_html__( 'Filesystem connection failed.', 'iloveimg-watermark' )
			);
		}

        global $wp_filesystem;

        if ( is_dir( $src ) ) {
            $wp_filesystem->mkdir( $dst );

            $files = scandir( $src );

            foreach ( $files as $file ) {
				if ( '.' !== $file && '..' !== $file ) {
					self::rcopy( "$src/$file", "$dst/$file" );
				}
            }
		} elseif ( file_exists( $src ) ) {
            $base_file_name             = basename( $src );
            $compare_dst_base_file_name = basename( $dst );

            if ( ! file_exists( $dst ) ) {
                $wp_filesystem->mkdir( $dst );
            }

            if ( $compare_dst_base_file_name === $base_file_name ) {
                copy( $src, $dst );
            } else {
                copy( $src, $dst . '/' . $base_file_name );
            }
        }
    }

    /**
     * Calculate the saving percentage achieved by watermarking images.
     *
     * This method calculates the percentage of space saved by comparing the sizes of the original images
     * with watermarking to the sizes of watermarked images. It takes an array of image data as input.
     *
     * @param array $images An array of image data containing initial and watermarked image sizes.
     * @return float The percentage of space saved by watermarking the images.
     */
    public static function get_saving( $images ) {
        $initial  = 0;
        $progress = 0;

        foreach ( $images as $image ) {
            if ( ! is_null( $image['watermarked'] ) ) {
                $initial  += $image['initial'];
                $progress += $image['watermarked'];
            }
        }

        return round( 100 - ( ( $progress * 100 ) / $initial ) );
    }

    /**
     * Get the count of enabled image sizes for watermarking.
     *
     * This method retrieves the count of enabled image sizes for watermarking from the plugin options.
     *
     * @return int The count of image sizes that are enabled for watermarking.
     */
    public static function get_sizes_enabled() {
        $_wm_options = json_decode( get_option( 'iloveimg_options_watermark' ), true );
        $image_sizes = $_wm_options['iloveimg_field_sizes'];
        $count       = 0;

        foreach ( $image_sizes as $image ) {
            if ( $image ) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * Check if a backup directory exists.
     *
     * This method checks for the existence of a backup directory within the specified folder.
     *
     * @return bool True if the backup directory exists, false otherwise.
     */
    public static function is_there_backup() {
        return is_dir( ILOVE_IMG_WM_BACKUP_FOLDER );
    }

    /**
     * Calculate the size of a folder and its contents recursively.
     *
     * This method calculates the total size of a folder and all its contents, including files and subdirectories.
     *
     * @param string $dir The path to the folder for which the size should be calculated.
     * @return int The total size of the folder and its contents in bytes.
     */
    public static function folder_size( $dir ) {
        $size = 0;

        foreach ( glob( rtrim( $dir, '/' ) . '/*', GLOB_NOSORT ) as $each ) {
            $size += is_file( $each ) ? filesize( $each ) : self::folder_size( $each );
        }

        return $size;
    }

    /**
     * Get the size of the backup folder in megabytes (MB).
     *
     * This method checks if a backup directory exists and calculates its size in megabytes.
     *
     * @return float The size of the backup folder in megabytes (MB). Returns 0 if the backup directory doesn't exist.
     */
    public static function get_size_backup() {
        if ( is_dir( ILOVE_IMG_WM_BACKUP_FOLDER ) ) {
            $folder = ILOVE_IMG_WM_BACKUP_FOLDER;

            $size = self::folder_size( $folder );

            return ( $size / 1024 ) / 1024;
        } else {
            return 0;
        }
    }

    /**
     * Check if automatic watermarking is enabled.
     *
     * This method retrieves the watermarking options and checks if automatic watermarking is enabled in the plugin's settings.
     *
     * @return int Returns 1 if automatic watermarking is enabled, and 0 if it's not.
     */
    public static function is_auto_watermark() {
        $_wm_options = json_decode( get_option( 'iloveimg_options_watermark' ), true );
        return ( isset( $_wm_options['iloveimg_field_autowatermark'] ) ) ? 1 : 0;
    }

    /**
     * Check if an image is configured as a watermark.
     *
     * This method checks whether an image has been configured as a watermark in the plugin's settings.
     *
     * @return int Returns 1 if an image is configured as a watermark, and 0 if it's not.
     */
    public static function is_watermark_image() {
        return get_option( 'iloveimg_options_is_watermark_image' ) ? 1 : 0;
    }

    /**
     * Check if watermarking is activated.
     *
     * This method retrieves the watermarking options and checks if watermarking is activated in the plugin's settings.
     *
     * @return int Returns 1 if watermarking is activated, and 0 if it's not.
     */
    public static function is_activated() {
        $_wm_options = json_decode( get_option( 'iloveimg_options_watermark' ), true );
        return ( isset( $_wm_options['iloveimg_field_watermark_activated'] ) ) ? 1 : 0;
    }

    /**
     * Get the count of watermarked images for a specific post or column.
     *
     * This method retrieves the count of images that have been watermarked for a specific post or column.
     *
     * @param int $column_id The post or column ID for which the watermarked image count should be determined.
     * @return int The count of watermarked images for the specified post or column.
     */
    public static function get_sizes_watermarked( $column_id ) {
        $images = get_post_meta( $column_id, 'iloveimg_watermark', true );
        $count  = 0;

        if ( ! $images ) {
            return $count;
        }

        foreach ( $images as $image ) {
            if ( isset( $image['watermarked'] ) ) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * Check if a user is logged in to an Iloveimg account.
     *
     * This method checks if a user is logged in to an Iloveimg account by inspecting plugin settings.
     *
     * @return bool Returns true if the user is logged in, and false if they are not.
     */
    public static function is_loggued() {
        if ( get_option( 'iloveimg_account' ) ) {
            $account = json_decode( get_option( 'iloveimg_account' ), true );
            if ( array_key_exists( 'error', $account ) ) {
                return false;
            }
            return true;
        } else {
            return false;
        }
    }

    /**
     * Render watermark details for a specific image.
     *
     * This method renders details about watermarking for a specific image, including the applied watermark status for different sizes.
     *
     * @param int $image_id The ID of the image for which watermark details should be rendered.
     */
    public static function render_watermark_details( $image_id ) {
        $_sizes             = get_post_meta( $image_id, 'iloveimg_watermark', true );
        $images_watermarked = self::get_sizes_watermarked( $image_id );

        ?>
        <div id="iloveimg_detaills_watermark_<?php echo (int) $image_id; ?>" style="display:none;">
            <table class="table__details__sizes">
                <tr>
                    <th><?php echo esc_html_x( 'File Name', 'column name', 'iloveimg-watermark' ); ?></th>
                    <th><?php echo esc_html_x( 'Watermark', 'column name', 'iloveimg-watermark' ); ?></th>
                    <?php
                    if ( $_sizes ) {
                        foreach ( $_sizes as $key => $size ) {
                            ?>
                            <tr>
                                <td><a href="<?php echo esc_url( wp_get_attachment_image_url( $image_id, $key ) ); ?>"  target="_blank"><?php echo esc_html( $key ); ?></a></td>
                                <td>
                                <?php
                                if ( isset( $size['watermarked'] ) ) {
                                    if ( $size['watermarked'] ) {
                                        echo esc_html_x( 'Applied', 'Watermark applied to an image', 'iloveimg-watermark' );
                                    } else {
                                        echo esc_html_x( 'Not applied', 'Watermark not applied to an image', 'iloveimg-watermark' );
                                    }
                                } else {
                                    echo esc_html_x( 'Not applied', 'Watermark not applied to an image', 'iloveimg-watermark' );
                                }
                                ?>
                                    </td>
                                </tr>
                            <?php
                        }
                    }
                    ?>
                </tr>
            </table>
        </div>
        <p>
            <?php
            // CONTRACT: `iloveimg_sizes_watermarked` is the shared completion class between this anchor
            // and the isDoneFragment() check in dev/js/watermark/index.js. Never rename on one side only —
            // the JS completion detection and client-side notice injection depend on this exact class name.
            ?>
            <a href="#TB_inline?&width=550&height=440&inlineId=iloveimg_detaills_watermark_<?php echo (int) $image_id; ?>" class="thickbox iloveimg_sizes_watermarked" title="<?php echo esc_html( get_the_title( $image_id ) ); ?>">
                <?php
                printf(
                    /* translators: %s: Number of watermarked image sizes */
                    esc_html__( 'Watermark applied to %s sizes', 'iloveimg-watermark' ),
                    (int) $images_watermarked
                );
                ?>
            </a>
        </p>
        <?php
    }

    /**
     * Return the effective watermark status for an attachment, resetting stale in-flight rows.
     *
     * Stuck-status pitfall: if a worker crashes (exception, timeout, server restart) after
     * setting status=1 but before the cleanup in Ilove_Img_Wm_Process, the row stays at
     * status=1 or status=3 forever — the button remains disabled and the spinner never stops.
     * This helper detects that condition and resets the row to status=0 so it renders an
     * enabled, clickable button again.
     *
     * Logic:
     *  - Statuses 0 and 2 are terminal (idle/failed and done); returned as-is, never reset.
     *  - Statuses 1 and 3 (processing / queued) are only "stuck" if the timestamp is missing
     *    or older than ILOVE_IMG_WM_PROCESS_TIMEOUT. A job started within the timeout window
     *    is left untouched to avoid racing a genuinely in-flight worker.
     *  - A missing iloveimg_watermark_started timestamp on a 1/3 row is treated as stale:
     *    the worker writes the timestamp at Process.php:132 *before* any API work, so a
     *    missing timestamp can only mean no active worker is running.
     *
     * @param int  $column_id   Post/attachment ID.
     * @param bool $page_render True when called during a cold page render (e.g. get_status_of_column()).
     *                          A queued (status=3) row is unconditionally reset to idle on cold renders
     *                          because there is no queue-drain worker; the queued state is only valid
     *                          while the originating request is still alive.  Default false preserves
     *                          existing behaviour for poll-endpoint and bulk-action callers.
     * @return int Effective status (possibly reset to 0).
     */
    public static function reset_if_stale( int $column_id, bool $page_render = false ): int {
        $status = (int) get_post_meta( $column_id, 'iloveimg_status_watermark', true );

        // Only processing (1) and queued (3) rows can be stuck; 0 and 2 are terminal.
        if ( 1 !== $status && 3 !== $status ) {
            return $status;
        }

        // On a cold page render an orphaned status=3 (queued) row must be cleared: there is
        // no persistent queue-drain worker, so a queued state left over from a previous request
        // will never be processed.  Status=1 is intentionally NOT cleared here — a genuinely
        // in-flight job still writes a fresh timestamp and must stay visible as "processing".
        if ( $page_render && 3 === $status ) {
            update_post_meta( $column_id, 'iloveimg_status_watermark', 0 );
            delete_post_meta( $column_id, 'iloveimg_watermark_started' );
            return 0;
        }

        $started = (int) get_post_meta( $column_id, 'iloveimg_watermark_started', true );

        // Fresh, genuinely in-flight job: leave it alone to avoid racing the worker.
        // Threshold mirrors Ilove_Img_Wm_Process::release_stalled_processes() for consistency.
        if ( $started && ( time() - $started ) < ILOVE_IMG_WM_PROCESS_TIMEOUT ) {
            return $status;
        }

        // Stale (timed out) or legacy row with no timestamp: treat as failed → idle.
        update_post_meta( $column_id, 'iloveimg_status_watermark', 0 );
        delete_post_meta( $column_id, 'iloveimg_watermark_started' );
        return 0;
    }

    /**
     * Get the status and actions related to watermarking for a specific post or column.
     *
     * This method retrieves the status and actions related to watermarking for a specific post or column, including the ability to add watermarks, view details, and manage settings.
     *
     * @param int  $column_id  The ID of the post or column for which watermarking status and actions should be determined.
     * @param bool $page_render True on cold page renders (resets orphaned status=3→0); false on trigger responses (keeps in-flight/queued status so a real poller is emitted).
     */
    public static function get_status_of_column( $column_id, bool $page_render = true ) {
        $post = get_post( $column_id );

        $img_nonce = wp_create_nonce( 'iloveimg_watermark_nonce' );

        if ( strpos( $post->post_mime_type, 'image/jpg' ) !== false || strpos( $post->post_mime_type, 'image/jpeg' ) !== false || strpos( $post->post_mime_type, 'image/png' ) !== false || strpos( $post->post_mime_type, 'image/gif' ) !== false ) :

            // reset_if_stale( …, true ) resets timed-out 1/3 rows AND orphaned status=3 rows to 0
            // so the button renders as enabled and no .iloveimg_watermarking poll div is emitted.
            $_sizes             = get_post_meta( $column_id, 'iloveimg_watermark', true );
            $status_watermark   = self::reset_if_stale( $column_id, $page_render );
            $images_watermarked = self::get_sizes_watermarked( $column_id );

            if ( $_sizes && $images_watermarked ) :
                self::render_watermark_details( $column_id );
                self::render_button_restore( $column_id );
            else :
                ?>
                         
                    <?php if ( self::is_loggued() ) : ?>
						<?php if ( self::get_sizes_enabled() ) : ?>
                            <button type="button" class="iloveimg-watermark button button-small button-primary" data-imgnonce="<?php echo sanitize_key( wp_unslash( $img_nonce ) ); ?>" data-id="<?php echo (int) $column_id; ?>" <?php echo ( 1 === $status_watermark || 3 === $status_watermark ) ? 'disabled="disabled"' : ''; ?>><?php echo esc_html_x( 'Watermark', 'button', 'iloveimg-watermark' ); ?></button>
                            <img class="iloveimg-spinner" src="<?php echo esc_url( plugins_url( '/assets/images/spinner.gif', __DIR__ ) ); ?>" width="20" height="20" style="<?php echo ( 1 === $status_watermark || 3 === $status_watermark ) ? '' : 'display: none;'; ?>; margin-top: 7px" />
                            <?php if ( 3 === $status_watermark ) : ?>
                                <!-- <p>In queue...</p> -->
                            <?php endif; ?>
                        <?php else : ?>
                            <a href="<?php echo esc_url( admin_url( 'admin.php?page=iloveimg-watermark-admin-page' ) ); ?>" class="iloveimg_link"><?php echo esc_html_x( 'Go to settings', 'button', 'iloveimg-watermark' ); ?></a>
							<?php
                        endif;
                    else :
						?>
                        <p><?php esc_html_e( 'Sign up required', 'iloveimg-watermark' ); ?></p>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=iloveimg-watermark-admin-page' ) ); ?>" class="iloveimg_link"><?php echo esc_html_x( 'Go to settings', 'button', 'iloveimg-watermark' ); ?></a>
						<?php
                    endif;
                    if ( 1 === $status_watermark || 3 === $status_watermark ) :
						?>
                        <?php // data-imgnonce is required: statusWatermark() includes it in the AJAX POST body so the handler's wp_verify_nonce() check passes. ?>
                        <div class="iloveimg_watermarking" style="display: none;" data-id="<?php echo (int) $column_id; ?>" data-imgnonce="<?php echo sanitize_key( wp_unslash( $img_nonce ) ); ?>"></div>
						<?php
                    endif;
            endif;
        endif;
    }

    /**
     * Get the count of posts or columns with watermark files (watermarked images).
     *
     * This method retrieves the count of posts or columns that have associated watermark files (watermarked images) in the database.
     *
     * @global wpdb $wpdb WordPress database access object.
     * @return int The count of posts or columns with watermark files.
     */
    public static function get_watermarked_files() {
        global $wpdb;
        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key = 'iloveimg_watermark'" ); // phpcs:ignore
    }

    /**
     * Get the total count of images in the WordPress site.
     *
     * This method retrieves the total count of images in the WordPress site, including images with specified MIME types.
     *
     * @return int The total count of images in the site.
     */
    public static function get_total_images() {
        $query_img_args = array(
			'post_type'      => 'attachment',
			'post_mime_type' => array(
				'jpg|jpeg|jpe' => 'image/jpeg',
				'gif'          => 'image/gif',
				'png'          => 'image/png',
			),
			'post_status'    => 'inherit',
			'posts_per_page' => -1,
        );

        $query_img = new WP_Query( $query_img_args );

        return (int) $query_img->post_count;
    }

    /**
     * Render a hidden element carrying authoritative overview counts.
     *
     * Emits a single <span> with the real watermarked-file count and total-image
     * count so the JS done-handler can SET the overview counter from server truth
     * instead of using an optimistic +1.  Called only through render_watermark_done_fragment(),
     * which the two AJAX done-branches in Ilove_Img_Wm_Plugin use — NOT from
     * render_watermark_details(), which is also used by the media-library column renderer
     * and must stay count-free.
     *
     * @return void
     */
    public static function render_overview_counts(): void {
        $wm_count    = (int) self::get_watermarked_files();
        $total_count = (int) self::get_total_images();
        echo '<span class="iloveimg-wm-counts" data-iloveimg-wm-count="' . esc_attr( (string) $wm_count ) . '" data-iloveimg-total-count="' . esc_attr( (string) $total_count ) . '"></span>';
    }

    /**
     * Map a URL inside the uploads folder to its absolute file path.
     *
     * Ignores the scheme, the query string, the fragment and percent-encoding, so versioned
     * (?iloveimg_v=) and https-rewritten URLs still resolve.
     *
     * @param string $url The image URL.
     *
     * @return string The absolute file path, or an empty string when the URL is outside uploads or unsafe.
     *
     * @since 3.0.0
     */
    public static function get_upload_path_from_url( string $url ): string {
        $uploads = wp_get_upload_dir();
        if ( empty( $uploads['baseurl'] ) || empty( $uploads['basedir'] ) ) {
            return '';
        }

        $url     = rawurldecode( (string) strtok( (string) preg_replace( '#^https?:#i', '', $url ), '?#' ) );
        $baseurl = trailingslashit( (string) preg_replace( '#^https?:#i', '', $uploads['baseurl'] ) );

        if ( 0 !== strpos( $url, $baseurl ) ) {
            return '';
        }

        $relative = substr( $url, strlen( $baseurl ) );

        // Never let a decoded URL escape the uploads folder or smuggle a NUL byte into a file call.
        if ( '' === $relative || false !== strpos( $relative, "\0" ) || in_array( '..', explode( '/', str_replace( '\\', '/', $relative ) ), true ) ) {
            return '';
        }

        return trailingslashit( $uploads['basedir'] ) . $relative;
    }

    /**
     * Get the version of a file: its modification time and size, as "<mtime>-<size>".
     *
     * The size is included so an overwrite within the same second (same mtime) with different
     * content still changes the version. The stat cache is cleared first because the watermark
     * request reads the version before overwriting the file and renders the done fragment in the
     * same request.
     *
     * @param string $path The absolute file path.
     *
     * @return string The "<mtime>-<size>" version, or an empty string when the file does not exist.
     *
     * @since 3.0.0
     */
    public static function get_file_version( string $path ): string {
        if ( '' === $path ) {
            return '';
        }

        clearstatcache( true, $path );

        if ( ! is_file( $path ) ) {
            return '';
        }

        $stat = stat( $path );

        return false === $stat ? '' : (int) $stat['mtime'] . '-' . (int) $stat['size'];
    }

    /**
     * Add the file version to an image URL so browsers fetch it again after it changes.
     *
     * Idempotent: an existing version arg is replaced, and other query args are kept.
     *
     * @param string $url The image URL.
     *
     * @return string The versioned URL, or the URL unchanged when it does not map to a file in uploads.
     *
     * @since 3.0.0
     */
    public static function add_version_to_url( string $url ): string {
        $version = self::get_file_version( self::get_upload_path_from_url( $url ) );
        if ( '' === $version ) {
            return $url;
        }

        return add_query_arg( self::IMAGE_VERSION_ARG, $version, $url );
    }

    /**
     * Render a hidden element mapping each size's URL to its current versioned URL.
     *
     * The JS done-handler uses it to refresh the row's <img> src and srcset in place.
     * The class name must not contain "iloveimg_watermarking" or "iloveimg_sizes_watermarked",
     * which the JS detects with substring checks.
     *
     * @param int $image_id The attachment ID.
     *
     * @return void
     *
     * @since 3.0.0
     */
    public static function render_image_urls( int $image_id ): void {
        $sizes    = array( 'full' );
        $metadata = wp_get_attachment_metadata( $image_id );
        if ( is_array( $metadata ) && ! empty( $metadata['sizes'] ) ) {
            $sizes = array_merge( $sizes, array_keys( $metadata['sizes'] ) );
        }

        $map = array();
        foreach ( $sizes as $size ) {
            $image = wp_get_attachment_image_src( $image_id, $size );
            if ( ! is_array( $image ) || empty( $image[0] ) ) {
                continue;
            }

            $base         = (string) strtok( $image[0], '?#' );
            $map[ $base ] = self::add_version_to_url( $image[0] );
        }

        echo '<span class="iloveimg-wm-image-urls" hidden data-iloveimg-wm-image-urls="' . esc_attr( (string) wp_json_encode( (object) $map ) ) . '"></span>';
    }

    /**
     * Render the fragment returned when a watermark job is done.
     *
     * Matches a done row rendered on page load (details plus restore button) and adds the
     * overview counts and the image URL map for the JS done-handler.
     *
     * @param int $image_id The attachment ID.
     *
     * @return void
     *
     * @since 3.0.0
     */
    public static function render_watermark_done_fragment( int $image_id ): void {
        self::render_watermark_details( $image_id );
        self::render_button_restore( $image_id );
        self::render_overview_counts();
        self::render_image_urls( $image_id );
    }

    /**
     * Get the statistics for file sizes of watermarked images.
     *
     * This method retrieves statistics for file sizes of watermarked images, including the total initial file sizes and the total processed (watermarked) file sizes.
     *
     * @global wpdb $wpdb WordPress database access object.
     * @return array An array containing two elements: the total initial file sizes and the total processed (watermarked) file sizes.
     */
    public static function get_files_sizes() {
        global $wpdb;
        $rows          = $wpdb->get_results( "SELECT * FROM $wpdb->postmeta WHERE meta_key = 'iloveimg_watermark'" ); // phpcs:ignore
        $total         = 0;
        $total_process = 0;

        foreach ( $rows as $row ) {
            $stadistics = json_decode( $row->meta_value, true );

            foreach ( $stadistics as $key => $value ) {
                $total         = $total + (int) $value['initial'];
                $total_process = $total_process + (int) $value['watermarked'];
            }
        }

        return array( $total, $total_process );
    }

    /**
     * Render the restore button for an image.
     *
     * This method generates and displays button restore of image compression for a specific attachment
     * identified by its image ID.
     *
     * @param int $image_id The ID of the attachment in the WordPress media library.
     *
     * @since 2.1.0
     */
    public static function render_button_restore( $image_id ) {
        $iloveimg_options_watermark = json_decode( get_option( 'iloveimg_options_watermark' ), true );
        $iloveimg_options_compress  = json_decode( get_option( 'iloveimg_options_compress' ), true );
        $backup_activated           = false;

        if ( ( isset( $iloveimg_options_compress['iloveimg_field_backup'] ) && 'on' === $iloveimg_options_compress['iloveimg_field_backup'] ) || ( isset( $iloveimg_options_watermark['iloveimg_field_backup'] ) && 'on' === $iloveimg_options_watermark['iloveimg_field_backup'] ) ) {
            $backup_activated = true;
        }

        $images_restore = get_option( 'iloveimg_images_to_restore' ) ? json_decode( get_option( 'iloveimg_images_to_restore' ), true ) : array();
        $img_nonce      = Ilove_Img_Wm_Plugin::get_img_nonce();

        ?>
            <?php if ( $backup_activated && in_array( $image_id, $images_restore, true ) ) : ?>
                <div class="iloveimg-watermark iloveimg_restore_button_wrapper">
                    <button class="iloveimg_restore_button button button-secondary" data-id="<?php echo intval( $image_id ); ?>" data-action="ilove_img_wm_restore">
                        <?php echo esc_html_x( 'Restore original', 'button', 'iloveimg-watermark' ); ?>
                    </button>
                    <br/>
                    <input type="hidden" id="_wpnonce" name="_wpnonce_iloveimg_wm_restore" value="<?php echo esc_html( $img_nonce ); ?>">
                    <p class="loading iloveimg-status" style="display: none; margin-top: 5px;">
                        <span>
                            <?php echo esc_html_x( 'Processing…', 'The file is being processed', 'iloveimg-watermark' ); ?>
                        </span>
                    </p>
                    <p class="error iloveimg-status" style="margin-top: 5px;">
                        <span>
                            <?php echo esc_html_x( 'Error processing. Please refresh and try again.', 'File processing had an error', 'iloveimg-watermark' ); ?>
                        </span>
                    </p>
                    <p class="success iloveimg-status" style="margin-top: 5px;">
                        <span>
                            <?php echo esc_html_x( 'Done. Please refresh the page.', 'File processing was successful', 'iloveimg-watermark' ); ?>
                        </span>
                    </p>
                </div>
            <?php endif; ?>
        <?php
    }

    /**
     * Regenerate attachment metadata
     *
     * @since      2.1.0
     * @param int $attachment_id File ID.
     */
    public static function regenerate_attachment_data( $attachment_id ) {

        if ( ! $attachment_id ) {
            return;
        }

        $file_path = get_attached_file( $attachment_id ); // Get File path of attachment
        $metadata  = wp_generate_attachment_metadata( $attachment_id, $file_path ); // Regenerate attachment metadata

        wp_update_attachment_metadata( $attachment_id, $metadata ); // Update new attachment metadata
    }

    /**
	 * Update option, works with multisite if enabled
	 *
	 * @since  2.2.4
	 * @param  string    $option Name of the option to update. Expected to not be SQL-escaped.
	 * @param  mixed     $value Option value. Must be serializable if non-scalar. Expected to not be SQL-escaped.
     * @param  bool      $update_all_sites Optional. Whether to update all sites in the network.
	 * @param  bool|null $autoload Optional. Whether to load the option when WordPress starts up. Accepts a boolean, or null.
	 */
	public static function update_option( $option, $value, $update_all_sites = false, $autoload = null ) {

		if ( ! is_multisite() ) {
			update_option( $option, $value, $autoload );
			return;
		}

        if ( ! $update_all_sites ) {
            self::switch_update_blog( get_current_blog_id(), $option, $value, $autoload );
            return;
        }

        $sites = get_sites();
        foreach ( $sites as $site ) {
            self::switch_update_blog( (int) $site->blog_id, $option, $value, $autoload );
        }
	}

    /**
     * Switch to blog and update option
     *
     * @since  2.2.4
     * @param  int       $blog_id ID of the blog to switch to.
     * @param  string    $option Name of the option to update.
     * @param  mixed     $value Option value.
     * @param  bool|null $autoload Whether to load the option when WordPress starts up.
     */
    private static function switch_update_blog( $blog_id, $option, $value, $autoload ) {
        switch_to_blog( $blog_id );
        update_option( $option, $value, $autoload );
        restore_current_blog();
    }

    /**
     * Read a numeric value from the account data returned by the iLoveAPI.
     *
     * @param mixed  $account       The decoded account data, which is null when the stored option is unreadable.
     * @param string $key           The key to read.
     * @param int    $default_value Returned when the key is missing or not numeric.
     *
     * @return int The value for the key.
     *
     * @since 3.0.0
     */
    public static function get_account_value( $account, $key, $default_value = 0 ) {

        if ( ! is_array( $account ) || ! isset( $account[ $key ] ) || ! is_numeric( $account[ $key ] ) ) {
            return $default_value;
        }

        return (int) $account[ $key ];
    }

    /**
     * Get the percentage of credits used, guarded against a missing or zero limit.
     *
     * @param int $used  The number of credits used.
     * @param int $limit The total number of credits available.
     *
     * @return float The percentage used, capped at 100.
     *
     * @since 3.0.0
     */
    public static function get_account_percent( $used, $limit ) {

        $limit = (int) $limit;

        if ( $limit <= 0 ) {
            return 0;
        }

        $percent = ( (int) $used * 100 ) / $limit;

        return ( $percent > 100 ) ? 100 : $percent;
    }

    /**
     * Check whether any credit tier still has credits available.
     *
     * A tier the user does not have reports 0/0, which must not count as exhausted:
     * otherwise a spent free tier reads as "out of credits" while a package still has
     * millions of files left.
     *
     * @param mixed $account The decoded account data, which is null when the stored option is unreadable.
     *
     * @return bool True when at least one funded tier has credits remaining.
     *
     * @since 3.0.0
     */
    public static function has_credits( $account ) {

        return self::get_remaining_credits( $account ) > 0;
    }

    /**
     * Count the credits still available across every funded tier.
     *
     * The free tier resets monthly and is usually the first to run out, so reporting it
     * alone makes a working account look exhausted. This is the number that decides
     * whether files can still be processed.
     *
     * @param mixed $account The decoded account data, which is null when the stored option is unreadable.
     *
     * @return int The credits remaining.
     *
     * @since 3.0.0
     */
    public static function get_remaining_credits( $account ) {

        $remaining = 0;

        foreach ( array( 'free', 'package', 'subscription' ) as $tier ) {
            $limit = self::get_account_value( $account, $tier . '_files_limit' );

            if ( $limit > 0 ) {
                $remaining += max( 0, $limit - self::get_account_value( $account, $tier . '_files_used' ) );
            }
        }

        return $remaining;
    }
}
