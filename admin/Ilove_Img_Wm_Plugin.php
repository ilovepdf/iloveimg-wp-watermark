<?php
namespace Ilove_Img_Wm;

/**
 * The admin-specific functionality of the plugin.
 *
 * @link       https://iloveimg.com/
 * @since      1.0.0
 *
 * @package    iloveimgwatermark
 * @subpackage iloveimgwatermark/admin
 */
class Ilove_Img_Wm_Plugin {
    /**
	 * The current version of the plugin.
	 *
	 * @since    1.0.0
	 * @access   public
	 * @var      string    VERSION    The current version of the plugin.
	 */
    const VERSION = '3.0.0';

    /**
	 * The unique identifier of this plugin.
	 *
	 * @since    1.0.0
	 * @access   public
	 * @var      string    NAME    The string used to uniquely identify this plugin.
	 */
	const NAME = 'Ilove_Img_Wm_plugin';

    /**
	 * The unique nonce identifier.
	 *
	 * @since    1.0.4
	 * @access   public
	 * @var      string    $img_nonce    The string used to uniquely nonce identify.
	 */
	protected static $img_nonce;

    /**
	 * File formats.
	 *
	 * @since    2.2.10
	 * @access   public
	 * @var      array    $accepted_file_format    List of accepted file formats.
	 */
	public static $accepted_file_format = array( 'image/jpeg', 'image/jpg', 'image/png', 'image/gif' );

    /**
	 * This constructor defines the core functionality of the plugin.
     *
     * In this method, we set the plugin's name and version for reference throughout the codebase. We also load any necessary dependencies, define the plugin's locale for translation purposes, and set up hooks for the admin area.
     *
     * This constructor is executed when the plugin is initialized.
	 *
	 * @since    1.0.0
	 */
    public function __construct() {
        add_action( 'admin_init', array( $this, 'admin_init' ) );
        // Register in all contexts (REST, CLI, cron) — not just admin. Priority 10 ensures
        // watermark runs before compress (priority 11) on the shared hook.
        add_filter( 'wp_generate_attachment_metadata', array( $this, 'process_attachment' ), 10, 2 );
        // Registered on every request (REST, WP-CLI, cron too) so deletes never orphan backup files.
        add_action( 'delete_attachment', array( $this, 'cleanup_on_delete' ) );
        // Hide the backup meta keys from custom-field edits (admin meta box, AJAX, REST).
        add_filter( 'is_protected_meta', array( $this, 'protect_backup_meta' ), 10, 2 );
        // Cross-plugin coordination: registered in the constructor (not admin_init) so the
        // listener is present in the compress worker's admin-ajax request and in WP-Cron.
        add_action( 'iloveimg_auto_process_done', array( $this, 'maybe_handoff' ), 10, 3 );
        add_action( 'iloveimg_wm_auto_retry', array( $this, 'run_auto_retry' ), 10, 2 );
    }

    /**
     * Initialize the admin functionalities and hooks for the ILoveImg Watermark plugin.
     *
     * This method sets up various admin-related functionalities and hooks for the ILoveImg Watermark plugin, including script enqueueing, column management, AJAX handlers, attachment processing, and more.
     *
     * @since    1.0.0
	 * @access   public
     */
    public function admin_init() {
        // create nonce
        self::$img_nonce = wp_create_nonce();

        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
        add_filter( 'manage_media_columns', array( $this, 'column_id' ) );
        add_filter( 'manage_media_custom_column', array( $this, 'column_id_row' ), 10, 2 );
        add_action( 'wp_ajax_ilove_img_wm_library', array( $this, 'ilove_img_wm_library' ) );
        add_action( 'wp_ajax_ilove_img_wm_restore_all', array( $this, 'ilove_img_wm_restore_all' ) );
        add_action( 'wp_ajax_ilove_img_wm_restore', array( $this, 'ilove_img_restore' ) );
        add_action( 'wp_ajax_ilove_img_wm_clear_backup', array( $this, 'ilove_img_wm_clear_backup' ) );
        add_action( 'wp_ajax_ilove_img_wm_library_is_watermarked', array( $this, 'ilove_img_wm_library_is_watermarked' ) );
        add_action( 'wp_ajax_ilove_img_wm_library_set_watermark_image', array( $this, 'ilove_img_wm_library_set_watermark_image' ) );
        add_filter( 'bulk_actions-upload', array( $this, 'add_bulk_watermark_action' ) );
        add_filter( 'handle_bulk_actions-upload', array( $this, 'handle_bulk_watermark_action' ), 10, 3 );
        add_filter( 'query_vars', array( $this, 'add_iloveimgwm_custom_query_vars' ) );
        add_action( 'attachment_submitbox_misc_actions', array( $this, 'show_media_info' ) );

        // Convert the legacy backup registry into per-attachment records (skips AJAX requests itself).
        Ilove_Img_Wm_Backup::maybe_migrate();

        $this->register_image_version_filters();

        // Always register show_notices: per-file processing notices and the C-warning
        // must render even when the compress plugin is active.
        add_action( 'admin_notices', array( $this, 'show_notices' ) );

        add_thickbox();
    }

    /**
     * Version the image URLs rendered in wp-admin so a watermark or Restore shows at once.
     *
     * Only called from admin_init (and the manual probe), so front-end URLs are untouched.
     *
     * @since 3.0.0
     *
     * @return void
     */
    public function register_image_version_filters(): void {
        add_filter( 'wp_get_attachment_image_src', array( $this, 'version_attachment_image_src' ), 10, 1 );
        add_filter( 'wp_calculate_image_srcset', array( $this, 'version_image_srcset' ), 10, 1 );
        add_filter( 'wp_prepare_attachment_for_js', array( $this, 'version_attachment_for_js' ), 10, 1 );
    }

    /**
     * Add the file version to the URL returned by wp_get_attachment_image_src().
     *
     * @since 3.0.0
     *
     * @param array|false $image Array of image data (url, width, height, is_intermediate), or false.
     *
     * @return array|false The image data with a versioned URL, or the input unchanged.
     */
    public function version_attachment_image_src( $image ) {
        if ( is_array( $image ) && isset( $image[0] ) && is_string( $image[0] ) && '' !== $image[0] ) {
            $image[0] = Ilove_Img_Wm_Resources::add_version_to_url( $image[0] );
        }

        return $image;
    }

    /**
     * Add the file version to every srcset candidate URL.
     *
     * @since 3.0.0
     *
     * @param mixed $sources The srcset sources keyed by width descriptor; other filters may pass a non-array.
     *
     * @return mixed The sources with versioned URLs, or the input unchanged.
     */
    public function version_image_srcset( $sources ) {
        if ( ! is_array( $sources ) ) {
            return $sources;
        }

        foreach ( $sources as $key => $source ) {
            if ( is_array( $source ) && isset( $source['url'] ) && is_string( $source['url'] ) ) {
                $sources[ $key ]['url'] = Ilove_Img_Wm_Resources::add_version_to_url( $source['url'] );
            }
        }

        return $sources;
    }

    /**
     * Add the file version to the size URLs sent to the media grid and modal.
     *
     * The top-level "url" stays unversioned: it is the "File URL" field, and the settings
     * watermark-image picker saves it.
     *
     * @since 3.0.0
     *
     * @param mixed $response The attachment data prepared for JavaScript; other filters may pass a non-array.
     *
     * @return mixed The attachment data with versioned size URLs, or the input unchanged.
     */
    public function version_attachment_for_js( $response ) {
        if ( ! is_array( $response ) || empty( $response['sizes'] ) || ! is_array( $response['sizes'] ) ) {
            return $response;
        }

        foreach ( $response['sizes'] as $size => $data ) {
            if ( is_array( $data ) && isset( $data['url'] ) && is_string( $data['url'] ) ) {
                $response['sizes'][ $size ]['url'] = Ilove_Img_Wm_Resources::add_version_to_url( $data['url'] );
            }
        }

        return $response;
    }

    /**
     * Shows an actionable notice when the compiled assets have not been built yet.
     */
    public function render_missing_build_notice() {
        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            wp_kses_post(
                sprintf(
                    /* translators: %s: command to run in the plugin directory. */
                    __( 'iLoveIMG Watermark: the build assets are missing. Run %s in the plugin directory.', 'iloveimg-watermark' ),
                    '<code>npm ci &amp;&amp; npm run build</code>'
                )
            )
        );
    }

    /**
	 * Register scripts and styles for the admin area functionality of the plugin.
     *
     * This method is responsible for registering the necessary scripts and styles for the admin area functionality of the plugin.
	 *
	 * @since    1.0.0
	 * @access   public
	 */
    public function enqueue_scripts() {

        global $pagenow, $hook_suffix;

		if ( ( 'upload.php' === $pagenow || 'iloveimg_page_iloveimg-watermark-admin-page' === $hook_suffix || 'iloveimg_page_iloveimg-compress-admin-page' === $hook_suffix || 'media-new.php' === $pagenow || 'post.php' === $pagenow ) && get_current_screen()->post_type !== 'product' ) {

            // Assets are built with `npm run build` and are git-ignored; a fresh clone must build them first.
            if ( ! file_exists( plugin_dir_path( __DIR__ ) . 'assets/js/main.min.js' ) ) {
                add_action( 'admin_notices', array( $this, 'render_missing_build_notice' ) );
                return;
            }

            wp_enqueue_script(
                self::NAME . '_spectrum_admin',
                plugins_url( '/assets/js/spectrum.min.js', __DIR__ ),
                array( 'jquery' ),
                '1.8.0',
                true
            );
            wp_enqueue_script(
                self::NAME . '_admin',
                plugins_url( '/assets/js/main.min.js', __DIR__ ),
                array( self::NAME . '_spectrum_admin', 'jquery', 'wp-i18n', 'common' ),
                filemtime( plugin_dir_path( __DIR__ ) . 'assets/js/main.min.js' ),
                true
            );

            // Set translations for the script.
            wp_set_script_translations( self::NAME . '_admin', 'iloveimg-watermark', plugin_dir_path( __DIR__ ) . 'languages' );

            // Localize script with necessary data.
            wp_localize_script(
                self::NAME . '_admin',
                'iloveimgWatermark',
                array(
                    'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
                    'nonce'           => wp_create_nonce( 'iloveimg_watermark_nonce' ),
                    'logoUrl'         => esc_url( ILOVE_IMG_WM_PLUGIN_URL . 'assets/images/logo.svg' ),
                    // Max concurrent in-flight files in the client pool; defaults to the (filtered)
                    // server gate so status-3 queued rows are rare.
                    // Override via the ilove_img_wm_bulk_concurrency filter.
                    'bulkConcurrency' => max( 1, (int) apply_filters( 'ilove_img_wm_bulk_concurrency', (int) apply_filters( 'ilove_img_wm_num_max_files', ILOVE_IMG_WM_NUM_MAX_FILES ) ) ),
                )
            );

            wp_enqueue_style(
                self::NAME . '_admin',
                plugins_url( '/assets/css/app.min.css', __DIR__ ),
                array(),
                filemtime( plugin_dir_path( __DIR__ ) . 'assets/css/app.min.css' )
            );
        }
    }

    /**
     * Handle the AJAX request to apply watermark to a media item.
     *
     * This method is responsible for processing an AJAX request to apply a watermark to a specific media item. It instantiates the `Ilove_Img_Wm_Process` class and uses it to watermark the attachment. The result is then rendered to display watermark details or an error message.
     */
    public function ilove_img_wm_library() {
        // Ensure the job always reaches a terminal status (2 or 0) even if the proxy
        // or client disconnects before the response is sent back (e.g. 40 s timeout).
        // The client polls through to the true outcome, so we just need PHP to persist it.
        ignore_user_abort( true );

        if ( ! isset( $_POST['imgnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['imgnonce'] ) ), 'iloveimg_watermark_nonce' ) ) {
            wp_send_json_error( __( 'Security check failed.', 'iloveimg-watermark' ), 401 );
        }

        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( __( 'You do not have permission to process files.', 'iloveimg-watermark' ), 403 );
        }

        $attachment_id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
        if ( ! $attachment_id ) {
            wp_send_json_error( __( 'Invalid attachment.', 'iloveimg-watermark' ), 400 );
        }

        if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
            wp_send_json_error( __( 'You cannot edit this attachment.', 'iloveimg-watermark' ), 403 );
        }

        $ilove  = new Ilove_Img_Wm_Process();
        $images = $ilove->watermark( $attachment_id );

        if ( ! $images['error'] ) {
            Ilove_Img_Wm_Resources::render_watermark_done_fragment( $attachment_id );

            if ( ! empty( $images['skipped'] ) ) {
                // Contract shared with the bulk client (and iloveimg-wp-compress): the image was already watermarked, nothing ran.
                echo '<span class="iloveimg-skipped" hidden></span>';
            }
        } else {
            $current_status = (int) get_post_meta( $attachment_id, 'iloveimg_status_watermark', true );
            if ( 1 === $current_status || 3 === $current_status ) {
                // Job is queued/in-flight: emit the .iloveimg_watermarking div so the
                // JS poller re-attaches and resolves to the terminal result.
                // page_render=false: this is the trigger response, NOT a cold render, so
                // the queued status MUST be kept (reset_if_stale would otherwise wipe a
                // fresh status=3 to 0 and suppress the poller — the WR/FR-W1 conflation bug).
                Ilove_Img_Wm_Resources::get_status_of_column( $attachment_id, false );
            } else {
                ?>
                <p><?php echo esc_html( $images['error_msg'] ); ?></p>
                <?php
            }
        }

        wp_die();
    }

    /**
     * Handle the AJAX request to restore every backed-up image, one batch per request.
     *
     * The client sends the returned `cursor` back until `done` is true. The cursor moves past
     * failed images too, so the loop always ends; failed images keep their backup for a retry.
     */
    public function ilove_img_wm_restore_all() {

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( __( 'You are not allowed to perform this action.', 'iloveimg-watermark' ), 403 );
        }

        check_ajax_referer( 'iloveimg_watermark_nonce', 'nonce' );

        $batch_size = 10;
        $cursor     = isset( $_POST['cursor'] ) ? absint( $_POST['cursor'] ) : 0;

        // One extra ID tells whether more images remain after this batch.
        $ids      = Ilove_Img_Wm_Backup::get_restorable_ids( $cursor, $batch_size + 1 );
        $restored = 0;
        $failed   = array();

        foreach ( array_slice( $ids, 0, $batch_size ) as $attachment_id ) {
            $result = Ilove_Img_Wm_Backup::restore( $attachment_id );

            if ( is_wp_error( $result ) ) {
                $failed[] = array(
                    'id'      => $attachment_id,
                    'message' => $result->get_error_message(),
                );
            } else {
                ++$restored;
            }

            $cursor = $attachment_id;
        }

        wp_send_json_success(
            array(
                'done'     => count( $ids ) <= $batch_size,
                'cursor'   => $cursor,
                'restored' => $restored,
                'failed'   => $failed,
            )
        );
    }

    /**
     * Handle the AJAX request to clear the backup of both iLoveIMG plugins.
     *
     * Deletes every backup file and record. Replies with a JSON error when the backup folder
     * could not be removed completely.
     */
    public function ilove_img_wm_clear_backup() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( __( 'You are not allowed to perform this action.', 'iloveimg-watermark' ), 403 );
        }

        check_ajax_referer( 'iloveimg_watermark_nonce', 'nonce' );

        $result = Ilove_Img_Wm_Backup::clear_all();

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message(), self::get_error_status( $result ) );
        }

        wp_send_json_success( __( 'The backup was deleted.', 'iloveimg-watermark' ) );
    }

    /**
     * Handle the AJAX request to check if a media item has been watermarked.
     *
     * Response contract:
     *  - Status 1 or 3 and genuinely in-flight (started within ILOVE_IMG_WM_PROCESS_TIMEOUT):
     *    HTTP 202, empty body → JS keeps polling (unambiguous "still processing" signal;
     *    HTTP 500 was previously used here but was silently rewritten to 200/empty by
     *    WP's _ajax_wp_die_handler, destroying the signal — 202 is intentional and survives).
     *  - Status 1 or 3 but stale (timed out or no timestamp), reset to 0 by reset_if_stale():
     *    falls through to the status-0 branch → HTTP 200, non-empty body with re-rendered button
     *    so the row recovers without a manual page reload.
     *  - Status 2 (done): HTTP 200, non-empty render_watermark_done_fragment() fragment.
     *  - Status 0 (idle/failed): HTTP 200, non-empty message + re-rendered clickable button.
     *
     * Stuck-status pitfall: without reset_if_stale(), a row whose worker crashed before
     * clearing iloveimg_watermark_started would stay at status 1/3 forever, keeping the
     * spinner visible and the button disabled indefinitely.
     */
    public function ilove_img_wm_library_is_watermarked() {
        if ( ! isset( $_POST['imgnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['imgnonce'] ) ), 'iloveimg_watermark_nonce' ) ) {
            wp_send_json_error( __( 'Security check failed.', 'iloveimg-watermark' ), 401 );
        }

        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( __( 'You do not have permission to process files.', 'iloveimg-watermark' ), 403 );
        }

        $attachment_id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
        if ( ! $attachment_id ) {
            wp_send_json_error( __( 'Invalid attachment.', 'iloveimg-watermark' ), 400 );
        }

        if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
            wp_send_json_error( __( 'You cannot edit this attachment.', 'iloveimg-watermark' ), 403 );
        }

        // reset_if_stale() resets timed-out 1/3 rows to 0 so they fall through below.
        // A fresh in-flight job (started within ILOVE_IMG_WM_PROCESS_TIMEOUT) is left as-is.
        $status_watermark = Ilove_Img_Wm_Resources::reset_if_stale( $attachment_id );

        if ( 1 === $status_watermark || 3 === $status_watermark ) {
            // Genuinely in-flight: HTTP 202 is an unambiguous "still processing" signal.
            // wp_die() is used (not http_response_code) because WP's _ajax_wp_die_handler
            // rewrites the status to 200/empty, destroying any raw 5xx signal — only
            // wp_die with 'response' survives the handler and reaches the client correctly.
            wp_die( '', '', array( 'response' => 202 ) );
        } elseif ( 2 === $status_watermark ) {
            // Completed: return the done fragment so JS can replace the cell in place.
            Ilove_Img_Wm_Resources::render_watermark_done_fragment( $attachment_id );
        } else {
            // Status 0 — either never processed, failed, or just reset from a stale 1/3.
            // Return a non-empty fragment so JS can update the cell and show a notice.
            esc_html_e( 'Watermarking didn\'t complete. Please try again.', 'iloveimg-watermark' );
            Ilove_Img_Wm_Resources::get_status_of_column( $attachment_id );
        }

        wp_die();
    }

    /**
     * Add a custom column to the media library for displaying watermarking status.
     *
     * This method adds a custom column to the media library for displaying the watermarking status of media items. It checks if the watermarking feature is activated, and if so, it adds the 'Status Watermark' column to the list of columns.
     *
     * @param array $columns An array of column names and labels.
     * @return array Modified array of column names and labels.
     */
    public function column_id( $columns ) {
        if ( (int) Ilove_Img_Wm_Resources::is_activated() === 0 ) {
            return $columns;
        }

        $columns['iloveimg_status_watermark'] = _x( 'Watermark status', 'column name', 'iloveimg-watermark' );

        return $columns;
    }

    /**
     * Display content in the custom 'Status Watermark' column of the media library.
     *
     * This method is responsible for displaying content in the custom 'Status Watermark' column of the media library. It checks if the specified column is 'iloveimg_status_watermark' and calls the `get_status_of_column` method to render the appropriate content for the column.
     *
     * @param string $column_name The name of the current column being processed.
     * @param int    $column_id The ID of the media item associated with the current column.
     */
    public function column_id_row( $column_name, $column_id ) {
        if ( 'iloveimg_status_watermark' === $column_name ) {
            Ilove_Img_Wm_Resources::get_status_of_column( $column_id );
        }
    }

    /**
     * Process attachments, update metadata, and potentially initiate watermarking.
     *
     * This method is responsible for processing attachments, updating metadata, and optionally initiating the watermarking process for a given attachment. It sets the initial watermarking status and decides whether to automatically watermark the attachment based on user settings and activation status.
     *
     * @param array $metadata Metadata for the attachment.
     * @param int   $attachment_id The ID of the attachment being processed.
     * @return array Modified metadata for the attachment.
     */
    public function process_attachment( $metadata, $attachment_id ) {
        $file = get_post( $attachment_id );

        if ( ! $file instanceof \WP_Post ) {
            return $metadata;
        }

        if ( ! in_array( $file->post_mime_type, self::$accepted_file_format, true ) ) {
            return $metadata;
        }

        // Idempotency guard: wp_generate_attachment_metadata can fire multiple times during the
        // client-side create→sideload→finalize upload flow (WP 5.7+). If this attachment was
        // already auto-dispatched within the last 120s, make this a FULL no-op — do not reset the
        // status (which would clobber an in-flight or finished job) and do not re-dispatch.
        if ( get_transient( 'iloveimg_wm_autodispatch_' . $attachment_id ) ) {
            return $metadata;
        }

        update_post_meta( $attachment_id, 'iloveimg_status_watermark', 0 ); // status no watermarked

        // Auto-watermark only when the user has explicitly enabled it in settings.
        // The former `elseif` branch here silently flipped `iloveimg_field_autowatermark` to 1
        // whenever a watermark image was configured — overriding the user's OFF setting and
        // triggering unexpected auto-processing on every upload. Removed: the user's setting
        // is now the single source of truth. is_watermark_image() / iloveimg_options_is_watermark_image
        // are left in place (used by the preview flow) but no longer drive auto-processing.
        if ( (int) Ilove_Img_Wm_Resources::is_auto_watermark() === 1 && Ilove_Img_Wm_Resources::is_loggued() && (int) Ilove_Img_Wm_Resources::is_activated() === 1 && ! Ilove_Img_Wm_Backup::has_backup( (int) $attachment_id ) ) {
            // Mark this attachment as auto-dispatched so duplicate metadata fires (handled by
            // the full no-op guard at the top of this method) do not dispatch again.
            set_transient( 'iloveimg_wm_autodispatch_' . $attachment_id, 1, 120 );

            if ( $this->compress_will_run() ) {
                // Suppress self-dispatch: compress will hand off via 'iloveimg_auto_process_done'
                // after it reaches a terminal outcome. The scheduled retry is the safety net.
                // Do NOT call wp_update_attachment_metadata here (design §Decision 4).
                update_post_meta( $attachment_id, 'iloveimg_status_watermark', 3 );
                update_post_meta( $attachment_id, 'iloveimg_watermark_started', time() );
                self::schedule_auto_retry( (int) $attachment_id );
            } else {
                wp_update_attachment_metadata( $attachment_id, $metadata );
                $this->async_watermark( $attachment_id );
            }
        }

        return $metadata;
    }

    /**
     * Set the watermark image option in user settings.
     *
     * This method handles an AJAX request to set the watermark image option in user settings. It unsets the automatic watermarking option and updates the watermark image option in user settings.
     */
    public function ilove_img_wm_library_set_watermark_image() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( __( 'You are not allowed to perform this action.', 'iloveimg-watermark' ), 403 );
        }

        check_ajax_referer( 'iloveimg_watermark_nonce', 'nonce' );

        $_wm_options = json_decode( get_option( 'iloveimg_options_watermark' ), true );
        unset( $_wm_options['iloveimg_field_autowatermark'] );

        Ilove_Img_Wm_Resources::update_option( 'iloveimg_options_watermark', wp_json_encode( $_wm_options ) );
        Ilove_Img_Wm_Resources::update_option( 'iloveimg_options_is_watermark_image', 1 );

        wp_die();
    }

    /**
     * Initiate asynchronous watermarking for a given attachment.
     *
     * This method initiates the asynchronous watermarking process for a specified attachment by sending an AJAX request to the WordPress server. It sets up the request parameters, including the action and attachment ID, and sends the request asynchronously.
     *
     * @param int $attachment_id The ID of the attachment to be watermarked.
     */
    public function async_watermark( $attachment_id ) {
        $args = array(
            'method'    => 'POST',
            'timeout'   => 0.01,
            'blocking'  => false,
            'body'      => array(
				'action'   => 'ilove_img_wm_library',
				'id'       => $attachment_id,
                'imgnonce' => wp_create_nonce( 'iloveimg_watermark_nonce' ),
			),
            'cookies'   => $_COOKIE,
            'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        );

        if ( getenv( 'WORDPRESS_HOST' ) !== false ) {
			wp_remote_post( getenv( 'WORDPRESS_HOST' ) . '/wp-admin/admin-ajax.php', $args );
		} else {
			wp_remote_post( admin_url( 'admin-ajax.php' ), $args );
		}
    }

    /**
     * Display notices to the user in the WordPress admin area.
     *
     * This method is responsible for displaying various notices to the user within the WordPress admin area. These notices provide important information or alerts related to the iLoveIMG plugin and user account status.
     * This method is typically used to show notices in the WordPress dashboard and is called within the admin_init() method.
     */
    public function show_notices() {
        $compress_active = self::check_iloveimg_plugins_is_activated();

        // C-warning: both auto-processes are ON but the sibling plugin is too old to cooperate.
        // Never disables any toggle — warn only (REQ-13).
        if ( (int) Ilove_Img_Wm_Resources::is_auto_watermark() === 1
            && $compress_active
            && $this->is_sibling_auto_compress_on()
            && ! defined( 'ILOVE_IMG_COMPRESS_HANDOFF_VERSION' )
        ) {
            ?>
            <div class="notice notice-warning is-dismissible">
                <p><strong>iLoveIMG</strong> - <?php esc_html_e( 'Auto-compress and auto-watermark are both enabled, but the plugins cannot coordinate because one is out of date. Update both plugins, or disable one auto-process, to avoid a transformation being skipped.', 'iloveimg-watermark' ); ?></p>
            </div>
            <?php
        }

        // Account / auth / credits notices: shown only when compress is not active so the two
        // plugins do not both show duplicate login/credits warnings for the shared account.
        if ( $compress_active ) {
            // Per-file processing notices queued by the async worker (shown once, then cleared).
            self::render_and_clear_notices();
            return;
        }

        if ( ! Ilove_Img_Wm_Resources::is_loggued() && get_current_screen()->parent_base !== 'iloveimg-admin-page' ) {
			?>
            <div class="notice notice-warning is-dismissible">
                <p><strong>iLoveIMG</strong> - <?php esc_html_e( 'Please log in or sign up to continue.', 'iloveimg-watermark' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=iloveimg-watermark-admin-page' ) ); ?>"><?php echo esc_html_x( 'Go to settings', 'button', 'iloveimg-watermark' ); ?></a></p>
            </div>
            <?php
        }

        if ( get_option( 'iloveimg_account_error' ) ) {
                $iloveimg_account_error = json_decode( get_option( 'iloveimg_account_error' ), true );
            if ( 'login' === $iloveimg_account_error['action'] ) :
                ?>
                <div class="notice notice-error is-dismissible">
                    <p><?php esc_html_e( 'Incorrect email or password.', 'iloveimg-watermark' ); ?></p>
                </div>
            <?php endif; ?>
            <?php if ( 'register' === $iloveimg_account_error['action'] ) : ?>
                <div class="notice notice-error is-dismissible">
                    <p><?php esc_html_e( 'This email is already in use.', 'iloveimg-watermark' ); ?></p>
                </div>
            <?php endif; ?>
            <?php if ( 'register_limit' === $iloveimg_account_error['action'] ) : ?>
                <div class="notice notice-error is-dismissible">
                    <p><?php esc_html_e( 'This plugin is already linked to another user. Please sign in with an existing account.', 'iloveimg-watermark' ); ?></p>
                </div>
            <?php endif; ?>
            <?php

        }
        // do query
        if ( get_option( 'iloveimg_account' ) ) {
            $account = json_decode( get_option( 'iloveimg_account' ), true );
            if ( ! array_key_exists( 'error', $account ) ) {
                $token    = $account['token'];
                $response = wp_remote_get(
                    add_query_arg( 'v', ILOVE_IMG_WM_API_CLIENT_VERSION, ILOVE_IMG_WM_USER_URL . '/' . $account['id'] ),
                    array(
                        'headers' => array( 'Authorization' => 'Bearer ' . $token ),
                    )
                );

                if ( ! is_wp_error( $response ) ) {

                    if ( 200 === $response['response']['code'] ) {
                        $account = json_decode( $response['body'], true );

                        if ( ! Ilove_Img_Wm_Resources::has_credits( $account ) ) {
                            ?>
                            <div class="notice notice-warning is-dismissible">
                                <p><strong>iLoveIMG</strong> - <?php esc_html_e( 'You\'re out of credits!', 'iloveimg-watermark' ); ?> <a href="https://iloveapi.com/pricing" target="_blank"><?php echo esc_html_x( 'Buy more credits', 'button', 'iloveimg-watermark' ); ?></a></p>
                            </div>
                            <?php
                        }
                    } else {
                        ?>
                        <div class="notice notice-error is-dismissible">
                            <p><strong>iLoveIMG</strong> - <?php esc_html_e( 'We couldn’t verify your iLoveAPI account. Please try again later.', 'iloveimg-watermark' ); ?></p>
                        </div>
                        <?php
                    }
                } else {
                    ?>
                    <div class="notice notice-error is-dismissible">
                        <p><strong>iLoveIMG</strong> - <?php esc_html_e( 'We couldn’t verify the status of your iLoveAPI account. Please try again later.', 'iloveimg-watermark' ); ?></p>
                    </div>
                    <?php
                }
			}
        }

        if ( get_current_screen()->parent_base === 'upload' && get_query_var( 'iloveimg-bulk-watermark' ) === 'js_required' ) {
            ?>
            <div class="notice notice-warning is-dismissible">
                <p><?php esc_html_e( 'Bulk watermarking requires JavaScript. Please enable it and try again.', 'iloveimg-watermark' ); ?></p>
            </div>
            <?php
        }

        // Per-file processing notices queued by the async worker (shown once, then cleared).
        self::render_and_clear_notices();
    }

    /**
     * Display additional iLoveIMG information in the WordPress media library.
     *
     * This method is responsible for adding a section to display iLoveIMG-related information for media attachments in the WordPress media library. It provides details about the watermarking status and a link to view watermark details.
     * This method is typically used to enhance the WordPress media library by adding iLoveIMG-specific details and is called within the `attachment_submitbox_misc_actions` hook.
     *
     * @since 1.0.0
     * @access public
     * @param \WP_Post $post Post object.
     */
    public function show_media_info( $post ) {
        $options = json_decode( get_option( 'iloveimg_options_watermark' ), true );

        if ( in_array( $post->post_mime_type, self::$accepted_file_format, true ) && isset( $options['iloveimg_field_watermark_activated'] ) ) {

            echo '<div class="misc-pub-section iloveimg-watermark-images">';
            echo '<h4>';
            echo esc_html_x( 'iLoveIMG Watermark', 'Subtitle for individual page of the file', 'iloveimg-watermark' );
            echo '</h4>';
            echo '<div class="iloveimg-container">';
            echo '<table><tr><td>';
            $status_watermark = get_post_meta( $post->ID, 'iloveimg_status_watermark', true );

            Ilove_Img_Wm_Resources::get_sizes_watermarked( $post->ID );

            if ( 2 === (int) $status_watermark ) {
                Ilove_Img_Wm_Resources::render_watermark_details( $post->ID );
                Ilove_Img_Wm_Resources::render_button_restore( $post->ID );
            } else {
                Ilove_Img_Wm_Resources::get_status_of_column( $post->ID );
            }

            echo '</td></tr></table>';
            echo '</div>';
            echo '</div>';
        }
    }

    /**
     * Decide whether the compress plugin will auto-compress this upload cooperatively.
     *
     * All four conditions must hold; if any fails we fall back to self-dispatch (REQ-09).
     *
     * @return bool True when watermark should suppress self-dispatch and await the handoff.
     */
    private function compress_will_run(): bool {
        // 1. Compress plugin must be active.
        if ( ! self::check_iloveimg_plugins_is_activated() ) {
            return false;
        }
        // 2. Compress auto-process option must be on (read shared option directly — no sibling class call).
        if ( ! $this->is_sibling_auto_compress_on() ) {
            return false;
        }
        // 3. Account must be logged in and watermark activated (reuse own helpers — same shared option).
        if ( ! Ilove_Img_Wm_Resources::is_loggued() || (int) Ilove_Img_Wm_Resources::is_activated() !== 1 ) {
            return false;
        }
        // 4. Compress plugin must expose the cooperation contract constant.
        if ( ! defined( 'ILOVE_IMG_COMPRESS_HANDOFF_VERSION' ) ) {
            return false;
        }
        return true;
    }

    /**
     * Whether the compress plugin has its auto-compress option enabled.
     *
     * Reads the shared iloveimg_options_compress WP option directly — never calls a compress class.
     *
     * @return bool
     */
    private function is_sibling_auto_compress_on(): bool {
        $opts = json_decode( get_option( 'iloveimg_options_compress' ), true );
        return is_array( $opts ) && isset( $opts['iloveimg_field_autocompress'] );
    }

    /**
     * Listen for the cross-plugin completion action and dispatch the watermark worker.
     *
     * Registered in the constructor so it is present in the compress worker's admin-ajax
     * request (REQ-11). $success is accepted but ignored for the gate: watermark runs on
     * the compressed file when compress succeeded, or on the original when it failed (REQ-17).
     *
     * @param int|mixed    $id      Attachment ID.
     * @param string|mixed $tool    The tool that completed ('compress' or 'watermark').
     * @param bool|mixed   $success Whether the tool succeeded (ignored for dispatch decision).
     *
     * @return void
     */
    public function maybe_handoff( $id, $tool, $success ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
        if ( 'compress' !== $tool ) {
            return;
        }
        if ( (int) Ilove_Img_Wm_Resources::is_auto_watermark() !== 1 ) {
            return;
        }
        if ( ! Ilove_Img_Wm_Resources::is_loggued() || (int) Ilove_Img_Wm_Resources::is_activated() !== 1 ) {
            return;
        }
        $id = (int) $id;
        // Already watermarked: idempotency guard (REQ-05/06).
        if ( Ilove_Img_Wm_Resources::get_sizes_watermarked( $id ) > 0 ) {
            return;
        }
        // Prove this came from an upload, not a manual/bulk compress, via the compress
        // autodispatch transient (120 s window). Without this gate any manual compress
        // would trigger auto-watermark, which is not the intended behaviour.
        if ( ! get_transient( 'iloveimg_compress_autodispatch_' . $id ) ) {
            return;
        }
        // Dispatch: set watermark transient (prevents double-dispatch) then fire worker.
        set_transient( 'iloveimg_wm_autodispatch_' . $id, 1, 120 );
        $this->async_watermark( $id );
    }

    /**
     * Cron callback: re-dispatch the watermark worker for a deferred attachment.
     *
     * Short-circuits without spending a credit when the job is already done (REQ-05).
     * Reschedules (bounded) when the job still needs running.
     *
     * @param int|mixed $id      Attachment ID.
     * @param int|mixed $attempt The attempt number just run (1-based).
     *
     * @return void
     */
    public function run_auto_retry( $id, $attempt ): void {
        $id      = (int) $id;
        $attempt = (int) $attempt;

        // Short-circuit: already done — no credit spent (REQ-05).
        if ( 2 === (int) get_post_meta( $id, 'iloveimg_status_watermark', true ) ) {
            return;
        }
        if ( Ilove_Img_Wm_Resources::get_sizes_watermarked( $id ) > 0 ) {
            return;
        }

        // Re-dispatch the async worker.
        set_transient( 'iloveimg_wm_autodispatch_' . $id, 1, 120 );
        $this->async_watermark( $id );

        // Reschedule bounded: schedule the NEXT attempt (REQ-12).
        $next = $attempt + 1;
        if ( $next <= ILOVE_IMG_WM_RETRY_MAX ) {
            self::schedule_auto_retry( $id, $next );
        }
    }

    /**
     * Schedule a single bounded retry for a deferred watermark job.
     *
     * Guarded by wp_next_scheduled so duplicate schedules are impossible.
     *
     * @param int $id      Attachment ID.
     * @param int $attempt Attempt number (1-based; 1 = first retry after the initial defer).
     *
     * @return void
     */
    public static function schedule_auto_retry( int $id, int $attempt = 1 ): void {
        if ( $attempt > ILOVE_IMG_WM_RETRY_MAX ) {
            return;
        }
        $hook = 'iloveimg_wm_auto_retry';
        $args = array( $id, $attempt );
        if ( wp_next_scheduled( $hook, $args ) ) {
            return;
        }
        $delays = array(
            1 => ILOVE_IMG_WM_RETRY_DELAY_1,
            2 => ILOVE_IMG_WM_RETRY_DELAY_2,
            3 => ILOVE_IMG_WM_RETRY_DELAY_3,
        );
        $delay  = isset( $delays[ $attempt ] ) ? $delays[ $attempt ] : ILOVE_IMG_WM_RETRY_DELAY_3;
        wp_schedule_single_event( time() + $delay, $hook, $args );
    }

    /**
     * Append a per-file notice to the site-wide transient queue.
     *
     * Written by the async worker (no current user) and surfaced on the next admin page load.
     * Uses a site transient so the notice survives the async gap (REQ-20).
     *
     * @param string $message Plain-text message (will be escaped on render).
     * @param string $type    'success' | 'error' | 'warning' | 'info'.
     *
     * @return void
     */
    public static function add_notice( string $message, string $type ): void {
        $notices   = get_site_transient( 'iloveimg_wm_notices' );
        $notices   = is_array( $notices ) ? $notices : array();
        $notices[] = array(
            'message' => $message,
            'type'    => $type,
        );
        set_site_transient( 'iloveimg_wm_notices', $notices, ILOVE_IMG_WM_NOTICE_TTL );
    }

    /**
     * Render all queued per-file notices and clear the transient (shown once).
     *
     * Called from show_notices() so notices appear on the next admin page load (REQ-18/20).
     * Degrades gracefully when the transient is absent or empty (REQ-20).
     *
     * @return void
     */
    public static function render_and_clear_notices(): void {
        $notices = get_site_transient( 'iloveimg_wm_notices' );
        if ( ! is_array( $notices ) || empty( $notices ) ) {
            return;
        }
        delete_site_transient( 'iloveimg_wm_notices' );
        $allowed_types = array( 'success', 'error', 'warning', 'info' );
        foreach ( $notices as $notice ) {
            if ( ! is_array( $notice ) || empty( $notice['message'] ) || empty( $notice['type'] ) ) {
                continue;
            }
            $type = in_array( $notice['type'], $allowed_types, true ) ? $notice['type'] : 'info';
            printf(
                // `inline` opts these out of WP core's common.js notice relocation (which otherwise moves them below the first .wrap h1/h2, e.g. the "Summary" heading); keeps them at the top of the page.
                '<div class="ipdf-notice ilovepdf-base__layout-flex notice notice-%1$s is-dismissible inline"><figure class="ipdf-logo ilovepdf-base__layout-flex ilovepdf-base__layout-items--center"><img src="%2$s" alt="logo iloveimg" /></figure><p>%3$s</p></div>',
                esc_attr( $type ),
                esc_url( ILOVE_IMG_WM_PLUGIN_URL . 'assets/images/logo.svg' ),
                esc_html( $notice['message'] )
            );
        }
    }

    /**
     * Check if any 'iloveimg' related plugins are activated.
     *
     * This function iterates through all installed plugins and checks if any of them are related to 'iloveimg'. It specifically
     * looks for plugins with names that start with 'iloveimg'. If such a plugin is found, it further checks if it is active.
     * If an active 'iloveimg' plugin related to 'compress' is found, it returns true.
     *
     * @return bool True if an active 'iloveimg' related plugin is found, false otherwise.
     */
    public static function check_iloveimg_plugins_is_activated() {
        $all_plugins = get_plugins();

        $iloveimg_compress_found = false;

        foreach ( $all_plugins as $plugin_file => $plugin_info ) {

            if ( strpos( $plugin_file, 'iloveimg' ) || strpos( $plugin_file, 'ilove-img' ) ) {

                if ( is_plugin_active( $plugin_file ) ) {

                    if ( strpos( $plugin_file, 'compress' ) !== false || 'iloveimg/ilove-img-compress.php' === $plugin_file ) {
                        $iloveimg_compress_found = true;

                        return $iloveimg_compress_found;
                    }
                }
            }
        }

        return $iloveimg_compress_found;
    }

    /**
     * Return Nonce security code.
     *
     * @since 1.0.4
     * @access public
     */
    public static function get_img_nonce() {
        return self::$img_nonce;
    }

    /**
     * Handle the AJAX request to restore an watermarked/compressed image.
     *
     * Copies the original back from the backup and verifies it before deleting the backup and
     * the processing state. Any failure keeps the backup, so the request can be retried.
     *
     * @since 2.1.0
     */
    public function ilove_img_restore() {

        if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'iloveimg_watermark_nonce' ) ) {
            wp_send_json_error( __( 'Couldn’t complete the request. Please refresh and try again.', 'iloveimg-watermark' ), 401 );
        }

        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( __( 'You do not have permission to process files.', 'iloveimg-watermark' ), 403 );
        }

        $attachment_id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
        if ( ! $attachment_id ) {
            wp_send_json_error( __( 'Error processing your request. Invalid Image ID', 'iloveimg-watermark' ), 400 );
        }

        if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
            wp_send_json_error( __( 'You cannot edit this attachment.', 'iloveimg-watermark' ), 403 );
        }

        $result = Ilove_Img_Wm_Backup::restore( $attachment_id );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message(), self::get_error_status( $result ) );
        }

        wp_send_json_success( __( 'File restored successfully.', 'iloveimg-watermark' ), 200 );
    }

    /**
     * HTTP status carried by a backup WP_Error, 500 when it has none.
     *
     * @param \WP_Error $error Error returned by Ilove_Img_Wm_Backup.
     * @return int
     */
    private static function get_error_status( \WP_Error $error ): int {
        $data = $error->get_error_data();

        return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
    }

    /**
     * Add bulk action
     *
     * @since 2.2.10
     * @param array $actions An array of the available bulk actions.
     */
    public function add_bulk_watermark_action( $actions ) {

        if ( get_option( 'iloveimg_account' ) ) {
            $actions['iloveimg_watermark'] = _x( 'Watermark', 'button', 'iloveimg-watermark' );
        }

        return $actions;
    }

    /**
     * Handle bulk watermark action
     *
     * @since 2.2.10
     * @param string $redirect_to The redirect URL.
     * @param string $doaction The action being taken.
     * @param array  $post_ids An array of post IDs.
     */
    public function handle_bulk_watermark_action( $redirect_to, $doaction, $post_ids ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
        if ( 'iloveimg_watermark' !== $doaction ) {
            return $redirect_to;
        }

        // Processing is browser-driven (sequential per-file AJAX, one image per request).
        // This server path is reached only when JS did NOT intercept the submit (e.g. JS disabled) —
        // never run the old all-at-once foreach, which is what exhausted memory. Inform the user.
        return add_query_arg( array( 'iloveimg-bulk-watermark' => 'js_required' ), 'upload.php' );
    }

    /**
     * Add custom query variables
     *
     * @since 2.2.10
     * @param array $qvars An array of query variables.
     */
    public function add_iloveimgwm_custom_query_vars( $qvars ) {
        $qvars[] = 'iloveimg-bulk-watermark';

        return $qvars;
    }

    /**
     * Clean up plugin data when an attachment is permanently deleted.
     *
     * Deletes the attachment's backup file. Core deletes the backup record meta afterwards.
     *
     * @since 3.0.0
     * @param int $post_id The ID of the attachment being deleted.
     */
    public function cleanup_on_delete( $post_id ) {
        Ilove_Img_Wm_Backup::delete_for_attachment( (int) $post_id );
    }

    /**
     * Mark the backup meta keys as protected so users cannot edit them as custom fields.
     *
     * Without this, anyone who can edit an attachment could point its backup record at another
     * attachment's backup, or set the processed marker to suppress backup creation.
     *
     * @since 3.0.0
     *
     * @param bool   $is_protected Whether the key is protected.
     * @param string $meta_key     The meta key.
     *
     * @return bool True for the backup record and processed marker keys, the input otherwise.
     */
    public function protect_backup_meta( $is_protected, $meta_key ) {
        if ( Ilove_Img_Wm_Backup::RECORD_META === $meta_key || Ilove_Img_Wm_Backup::PROCESSED_META === $meta_key ) {
            return true;
        }

        return $is_protected;
    }
}
