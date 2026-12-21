<?php
/**
 * Manual probe: verifies that the watermark job refuses to re-watermark an already watermarked image and
 * refuses to start a second job for an image in flight (change "bulk-skip-processed"), through the real
 * Ilove_Img_Wm_Process::watermark() and the real ilove_img_wm_library() AJAX handler.
 *
 * No iLoveIMG API call is made and no quota is used: for the whole run the configured watermark sizes are
 * emptied in this process only (a pre_option filter, nothing is saved), so a job that is NOT refused stops at
 * the size validation. The probe proves it with the ilove_img_wm_completed action firing 0 times.
 *
 * Usage, from the WordPress root (e.g. Local's "Open site shell"):
 *
 *     wp eval-file wp-content/plugins/iloveimg-wp-watermark/tests/manual/verify-bulk-skip.php <attachment-id>
 *
 * Use a DEDICATED TEST IMAGE. The probe overwrites its watermark/compress/backup metas while it runs and
 * restores them (and the queue lock option) in a finally block. It aborts when the attachment is not an
 * accepted image, or when the site's queue lock is held (a job may be running). Each check prints PASS or
 * FAIL and the probe exits with a non-zero code when any check FAILs.
 *
 * Checks (spec scenario in quotes):
 *   (a) "Direct request for a watermarked image": skipped, nothing written.
 *   (b) "Watermarked image while the processing queue is busy": skipped with the queue lock held, status stays 2.
 *   (c) "Watermarked image whose status was reset": status 0 with a result, skipped.
 *   (d) "Watermarked image without a backup, then restore": no backup record, skipped, no backup created.
 *   (e) "Bulk selection includes an image being watermarked": error result, nothing written.
 *   (f) "Result with no watermarked size": not skipped.
 *   (g) "Image only compressed by the sibling plugin": not skipped.
 *   Handler: skip marker on a skip, poll fragment and no marker when in flight, "Unauthorized request for a
 *   watermarked image" (invalid nonce): no marker and no fragment.
 *
 * Runs as the current user (global "wp --user=<id>") or, when that user cannot upload files, as the first
 * administrator. Nonces are never printed.
 *
 * @package Ilove_Img_Wm
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 'Run this file with: wp eval-file <path>' . PHP_EOL );
}

use Ilove_Img_Wm\Ilove_Img_Wm_Backup;
use Ilove_Img_Wm\Ilove_Img_Wm_Plugin;
use Ilove_Img_Wm\Ilove_Img_Wm_Process;

// ---------------------------------------------------------------------------
// Reporting
// ---------------------------------------------------------------------------

/**
 * Counts and prints one check.
 *
 * @param string $label  What is checked.
 * @param bool   $ok     Result.
 * @param string $detail Extra information shown on FAIL.
 * @return bool The result, for chaining.
 */
function ilove_img_wm_probe_check( $label, $ok, $detail = '' ) {
	if ( ! $ok ) {
		ilove_img_wm_probe_fails( 1 );
	}

	WP_CLI::log( ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( ( ! $ok && '' !== $detail ) ? ' (' . $detail . ')' : '' ) );

	return (bool) $ok;
}

/**
 * Number of FAILs so far.
 *
 * @param int $add FAILs to add.
 * @return int
 */
function ilove_img_wm_probe_fails( $add = 0 ) {
	static $fails = 0;

	$fails += $add;

	return $fails;
}

/**
 * Number of times ilove_img_wm_completed fired (it fires once per size sent to the API).
 *
 * @param int $add Calls to add.
 * @return int
 */
function ilove_img_wm_probe_api_calls( $add = 0 ) {
	static $calls = 0;

	$calls += $add;

	return $calls;
}

/**
 * Prints the summary and exits non-zero when any check FAILed.
 *
 * @return void
 */
function ilove_img_wm_probe_finish() {
	$fails = ilove_img_wm_probe_fails();

	WP_CLI::log( sprintf( '== %d FAIL ==', $fails ) );

	if ( $fails > 0 ) {
		WP_CLI::halt( 1 );
	}
}

// ---------------------------------------------------------------------------
// State helpers
// ---------------------------------------------------------------------------

/**
 * Post metas the probe sets, compares and restores.
 *
 * @return string[]
 */
function ilove_img_wm_probe_state_metas() {
	return array(
		Ilove_Img_Wm_Backup::RECORD_META,
		Ilove_Img_Wm_Backup::PROCESSED_META,
		'iloveimg_status_watermark',
		'iloveimg_watermark',
		'iloveimg_watermark_started',
		'iloveimg_status_compress',
		'iloveimg_compress',
		'iloveimg_compress_started',
	);
}

/**
 * Fresh read of every value of a post meta (another process may have just written it).
 *
 * @param int    $id  Attachment ID.
 * @param string $key Meta key.
 * @return array
 */
function ilove_img_wm_probe_meta_values( $id, $key ) {
	wp_cache_delete( $id, 'post_meta' );

	return get_post_meta( $id, $key, false );
}

/**
 * Fresh read of a single post meta value.
 *
 * @param int    $id  Attachment ID.
 * @param string $key Meta key.
 * @return mixed
 */
function ilove_img_wm_probe_meta( $id, $key ) {
	wp_cache_delete( $id, 'post_meta' );

	return get_post_meta( $id, $key, true );
}

/**
 * Replaces the state metas with the given ones (every other state meta is deleted).
 *
 * @param int   $id    Attachment ID.
 * @param array $metas Meta key => value to set.
 * @return void
 */
function ilove_img_wm_probe_set_state( $id, array $metas ) {
	foreach ( ilove_img_wm_probe_state_metas() as $key ) {
		delete_post_meta( $id, $key );
	}

	foreach ( $metas as $key => $value ) {
		update_post_meta( $id, $key, $value );
	}

	wp_cache_delete( $id, 'post_meta' );
}

/**
 * Absolute paths of every file of the attachment: the original and each generated size.
 *
 * @param int $id Attachment ID.
 * @return string[]
 */
function ilove_img_wm_probe_files( $id ) {
	$full  = (string) get_attached_file( $id, true );
	$files = array( $full );
	$meta  = wp_get_attachment_metadata( $id );

	if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
		foreach ( $meta['sizes'] as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$files[] = trailingslashit( dirname( $full ) ) . $size['file'];
			}
		}
	}

	return array_values( array_unique( $files ) );
}

/**
 * Hash and modification time of every file of the attachment.
 *
 * @param int $id Attachment ID.
 * @return array Path => array( sha1, mtime ).
 */
function ilove_img_wm_probe_file_state( $id ) {
	clearstatcache();

	$state = array();
	foreach ( ilove_img_wm_probe_files( $id ) as $path ) {
		$state[ $path ] = is_file( $path ) ? array( sha1_file( $path ), filemtime( $path ) ) : array( '', 0 );
	}

	return $state;
}

/**
 * Everything a refused request must leave untouched: state metas, queue lock option and files.
 *
 * @param int $id Attachment ID.
 * @return array
 */
function ilove_img_wm_probe_snapshot( $id ) {
	$snapshot = array();

	foreach ( ilove_img_wm_probe_state_metas() as $key ) {
		$snapshot[ $key ] = ilove_img_wm_probe_meta_values( $id, $key );
	}

	$snapshot['queue_lock'] = get_option( 'iloveimg_wm_queue_lock', false );
	$snapshot['files']      = ilove_img_wm_probe_file_state( $id );

	return $snapshot;
}

/**
 * Restores the state metas from a snapshot taken with ilove_img_wm_probe_snapshot().
 *
 * @param int   $id       Attachment ID.
 * @param array $snapshot The snapshot.
 * @return void
 */
function ilove_img_wm_probe_restore_metas( $id, array $snapshot ) {
	foreach ( ilove_img_wm_probe_state_metas() as $key ) {
		delete_post_meta( $id, $key );

		foreach ( (array) ( $snapshot[ $key ] ?? array() ) as $value ) {
			add_post_meta( $id, $key, wp_slash( $value ) );
		}
	}

	wp_cache_delete( $id, 'post_meta' );
}

/**
 * The iloveimg_watermark meta of a watermarked image: the original and each generated size are watermarked.
 *
 * @param int $id Attachment ID.
 * @return array
 */
function ilove_img_wm_probe_watermarked_result( $id ) {
	$result = array( 'full' => array( 'watermarked' => 1 ) );
	$meta   = wp_get_attachment_metadata( $id );

	if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
		foreach ( array_keys( $meta['sizes'] ) as $size ) {
			$result[ $size ] = array( 'watermarked' => 1 );
		}
	}

	return $result;
}

/**
 * Runs the real job on the attachment and reports its result.
 *
 * @param int $id Attachment ID.
 * @return array
 */
function ilove_img_wm_probe_run( $id ) {
	$result = ( new Ilove_Img_Wm_Process() )->watermark( $id );

	return is_array( $result ) ? $result : array( 'error' => true );
}

// ---------------------------------------------------------------------------
// AJAX helper
// ---------------------------------------------------------------------------

/**
 * Runs the REAL ilove_img_wm_library() handler and reads its output.
 *
 * The handler ends through wp_die() or wp_send_json_*(); in AJAX mode that goes through the wp_die_ajax_handler
 * filter, which points to a handler that throws instead of ending the process. The HTTP status is read from the
 * status_header filter.
 *
 * @param array $post Request fields.
 * @return array{status: int, raw: string, error: string}
 */
function ilove_img_wm_probe_handler( array $post ) {
	$captured    = array( 'status' => 0 );
	$die_handler = static function () {
		return static function () {
			throw new RuntimeException( 'ilove_img_wm_probe_wp_die' );
		};
	};
	$status_hook = static function ( $header, $code ) use ( &$captured ) {
		$captured['status'] = (int) $code;

		return $header;
	};
	$saved_post  = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- CLI probe seeding the request the handler verifies.
	$saved_req   = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$_POST       = $post;
	$_REQUEST    = $post;

	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', $die_handler );
	add_filter( 'status_header', $status_hook, 10, 2 );

	ob_start();
	$error = 'handler returned without ending the request';
	try {
		( new Ilove_Img_Wm_Plugin() )->ilove_img_wm_library();
	} catch ( Throwable $e ) {
		// The handler always ends through wp_die(), intercepted above.
		$error = ( 'ilove_img_wm_probe_wp_die' === $e->getMessage() ) ? '' : get_class( $e ) . ': ' . $e->getMessage();
	} finally {
		$raw = (string) ob_get_clean();
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', $die_handler );
		remove_filter( 'status_header', $status_hook, 10 );
		$_POST    = $saved_post;
		$_REQUEST = $saved_req;
	}

	return array(
		'status' => $captured['status'],
		'raw'    => $raw,
		'error'  => $error,
	);
}

// ---------------------------------------------------------------------------
// Checks
// ---------------------------------------------------------------------------

/**
 * Server guard: Ilove_Img_Wm_Process::watermark().
 *
 * @param int $id Attachment ID.
 * @return void
 */
function ilove_img_wm_probe_check_guard( $id ) {
	$result_meta = ilove_img_wm_probe_watermarked_result( $id );
	$not_set_up  = __( 'No watermark is configured. Set up the watermark in the plugin settings before applying it.', 'iloveimg-watermark' );

	// (a) Direct request for a watermarked image.
	ilove_img_wm_probe_set_state(
		$id,
		array(
			'iloveimg_status_watermark'         => 2,
			'iloveimg_watermark'                => $result_meta,
			'iloveimg_watermark_started'        => 1, // Sentinel: a skip must not delete or rewrite it.
			Ilove_Img_Wm_Backup::RECORD_META    => 'iloveimg-probe-bulk-skip.jpg',
			Ilove_Img_Wm_Backup::PROCESSED_META => 1,
		)
	);
	$before = ilove_img_wm_probe_snapshot( $id );
	$result = ilove_img_wm_probe_run( $id );
	ilove_img_wm_probe_check( '(a) watermarked image: result is error=false, skipped=true', false === ( $result['error'] ?? null ) && true === ( $result['skipped'] ?? null ), wp_json_encode( array_keys( $result ) ) );
	ilove_img_wm_probe_check( '(a) the result carries the existing watermark meta', ( $result['images'] ?? null ) === $result_meta );
	ilove_img_wm_probe_check( '(a) status, _started, processed marker, backup record, watermark meta and file hash/mtime of every size unchanged', ilove_img_wm_probe_snapshot( $id ) === $before );

	// (b) Watermarked image while the processing queue is busy.
	$lock_time = time();
	add_option( 'iloveimg_wm_queue_lock', $lock_time, '', false );
	ilove_img_wm_probe_set_state(
		$id,
		array(
			'iloveimg_status_watermark' => 2,
			'iloveimg_watermark'        => $result_meta,
		)
	);
	$before = ilove_img_wm_probe_snapshot( $id );
	$result = ilove_img_wm_probe_run( $id );
	ilove_img_wm_probe_check( '(b) queue lock held: skipped', false === ( $result['error'] ?? null ) && true === ( $result['skipped'] ?? null ) );
	ilove_img_wm_probe_check( '(b) status stays 2 (not downgraded to 3)', 2 === (int) ilove_img_wm_probe_meta( $id, 'iloveimg_status_watermark' ) );
	ilove_img_wm_probe_check( '(b) the queue lock is untouched (same value, still held)', (int) get_option( 'iloveimg_wm_queue_lock', 0 ) === $lock_time && ilove_img_wm_probe_snapshot( $id ) === $before );
	delete_option( 'iloveimg_wm_queue_lock' );

	// (c) Watermarked image whose status was reset.
	ilove_img_wm_probe_set_state(
		$id,
		array(
			'iloveimg_status_watermark' => 0,
			'iloveimg_watermark'        => $result_meta,
		)
	);
	$before = ilove_img_wm_probe_snapshot( $id );
	$result = ilove_img_wm_probe_run( $id );
	ilove_img_wm_probe_check( '(c) status 0 with a watermark result: skipped', false === ( $result['error'] ?? null ) && true === ( $result['skipped'] ?? null ) );
	ilove_img_wm_probe_check( '(c) nothing written (status still 0)', ilove_img_wm_probe_snapshot( $id ) === $before );

	// (d) Watermarked image without a backup (backups are forced on for this process).
	ilove_img_wm_probe_set_state(
		$id,
		array(
			'iloveimg_status_watermark' => 2,
			'iloveimg_watermark'        => $result_meta,
		)
	);
	$before = ilove_img_wm_probe_snapshot( $id );
	$result = ilove_img_wm_probe_run( $id );
	ilove_img_wm_probe_check( '(d) backups enabled, no backup record: skipped', Ilove_Img_Wm_Backup::is_enabled() && false === ( $result['error'] ?? null ) && true === ( $result['skipped'] ?? null ) );
	ilove_img_wm_probe_check( '(d) no backup record or file created from the watermarked file', ! Ilove_Img_Wm_Backup::has_backup( $id ) && null === Ilove_Img_Wm_Backup::get_backup_path( $id ) && '' === ilove_img_wm_probe_meta( $id, Ilove_Img_Wm_Backup::RECORD_META ) );
	ilove_img_wm_probe_check( '(d) nothing else written', ilove_img_wm_probe_snapshot( $id ) === $before );

	// (e) Bulk selection includes an image being watermarked.
	$started = time();
	ilove_img_wm_probe_set_state(
		$id,
		array(
			'iloveimg_status_watermark'  => 1,
			'iloveimg_watermark_started' => $started,
		)
	);
	$before = ilove_img_wm_probe_snapshot( $id );
	$result = ilove_img_wm_probe_run( $id );
	ilove_img_wm_probe_check( '(e) status 1, fresh start, no result: error result, not skipped', true === ( $result['error'] ?? null ) && empty( $result['skipped'] ) && ( $result['error_msg'] ?? '' ) !== $not_set_up, wp_json_encode( $result ) );
	ilove_img_wm_probe_check( '(e) status, timestamp, metas and files unchanged', ilove_img_wm_probe_snapshot( $id ) === $before && 1 === (int) ilove_img_wm_probe_meta( $id, 'iloveimg_status_watermark' ) && (int) ilove_img_wm_probe_meta( $id, 'iloveimg_watermark_started' ) === $started );

	// (f) Result with no watermarked size: every size null. The job is not refused and stops at size validation.
	ilove_img_wm_probe_set_state(
		$id,
		array(
			'iloveimg_status_watermark' => 2,
			'iloveimg_watermark'        => array(
				'full' => array( 'watermarked' => null ),
			),
		)
	);
	$result = ilove_img_wm_probe_run( $id );
	ilove_img_wm_probe_check( '(f) result with no watermarked size: not skipped (the job went on to the size validation)', true === ( $result['error'] ?? null ) && empty( $result['skipped'] ) && ( $result['error_msg'] ?? '' ) === $not_set_up, wp_json_encode( $result ) );

	// (g) Image only compressed by the sibling plugin.
	ilove_img_wm_probe_set_state(
		$id,
		array(
			'iloveimg_status_compress' => 2,
			'iloveimg_compress'        => array( 'full' => array( 'compressed' => 1 ) ),
		)
	);
	$result = ilove_img_wm_probe_run( $id );
	ilove_img_wm_probe_check( '(g) only a compress result: not skipped (the job went on to the size validation)', true === ( $result['error'] ?? null ) && empty( $result['skipped'] ) && ( $result['error_msg'] ?? '' ) === $not_set_up, wp_json_encode( $result ) );
}

/**
 * AJAX handler: ilove_img_wm_library().
 *
 * @param int $id Attachment ID.
 * @return void
 */
function ilove_img_wm_probe_check_handler( $id ) {
	$nonce       = wp_create_nonce( 'iloveimg_watermark_nonce' );
	$request     = array(
		'id'       => $id,
		'imgnonce' => $nonce,
	);
	$result_meta = ilove_img_wm_probe_watermarked_result( $id );

	// Skip case.
	ilove_img_wm_probe_set_state(
		$id,
		array(
			'iloveimg_status_watermark' => 2,
			'iloveimg_watermark'        => $result_meta,
		)
	);
	$before = ilove_img_wm_probe_snapshot( $id );
	$res    = ilove_img_wm_probe_handler( $request );
	ilove_img_wm_probe_check( 'handler, watermarked image: the done fragment and the skip marker are returned', '' === $res['error'] && false !== strpos( $res['raw'], 'iloveimg_sizes_watermarked' ) && false !== strpos( $res['raw'], '<span class="iloveimg-skipped" hidden></span>' ), $res['error'] );
	ilove_img_wm_probe_check( 'handler, watermarked image: nothing written', ilove_img_wm_probe_snapshot( $id ) === $before );

	// In-flight case.
	ilove_img_wm_probe_set_state(
		$id,
		array(
			'iloveimg_status_watermark'  => 1,
			'iloveimg_watermark_started' => time(),
		)
	);
	$res = ilove_img_wm_probe_handler( $request );
	ilove_img_wm_probe_check( 'handler, image in flight: the poll fragment is returned without the skip marker', '' === $res['error'] && false !== strpos( $res['raw'], 'iloveimg_watermarking' ) && false === strpos( $res['raw'], 'iloveimg-skipped' ), $res['error'] );

	// Unauthorized request for a watermarked image: an invalid nonce.
	ilove_img_wm_probe_set_state(
		$id,
		array(
			'iloveimg_status_watermark' => 2,
			'iloveimg_watermark'        => $result_meta,
		)
	);
	$before = ilove_img_wm_probe_snapshot( $id );
	$res    = ilove_img_wm_probe_handler(
		array(
			'id'       => $id,
			'imgnonce' => 'invalid',
		)
	);
	ilove_img_wm_probe_check( 'handler, invalid nonce: rejected with HTTP 401 and no skip marker or fragment', '' === $res['error'] && 401 === $res['status'] && false === strpos( $res['raw'], 'iloveimg-skipped' ) && false === strpos( $res['raw'], 'iloveimg_sizes_watermarked' ), $res['error'] . ' HTTP ' . $res['status'] );
	ilove_img_wm_probe_check( 'handler, invalid nonce: nothing written', ilove_img_wm_probe_snapshot( $id ) === $before );
}

// ---------------------------------------------------------------------------
// Arguments and bootstrap
// ---------------------------------------------------------------------------

$ilove_img_wm_args = ( isset( $args ) && is_array( $args ) ) ? array_values( $args ) : array();

if ( 1 !== count( $ilove_img_wm_args ) || ! ctype_digit( (string) $ilove_img_wm_args[0] ) || (int) $ilove_img_wm_args[0] < 1 ) {
	WP_CLI::error( 'Usage: wp eval-file <this file> <attachment-id>. See the file header.' );
}

$ilove_img_wm_id = (int) $ilove_img_wm_args[0];

if ( 'attachment' !== get_post_type( $ilove_img_wm_id ) || ! in_array( get_post_mime_type( $ilove_img_wm_id ), Ilove_Img_Wm_Plugin::$accepted_file_format, true ) ) {
	WP_CLI::error( sprintf( 'Attachment %d does not exist or is not an accepted image (%s).', $ilove_img_wm_id, implode( ', ', Ilove_Img_Wm_Plugin::$accepted_file_format ) ) );
}

if ( false !== get_option( 'iloveimg_wm_queue_lock', false ) ) {
	WP_CLI::error( 'The watermark queue lock is held (a job may be running). Run the probe when the site is idle.' );
}

// The handler checks capabilities and nonces of the current user.
if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $ilove_img_wm_id ) ) {
	$ilove_img_wm_admins = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
			'fields' => 'ID',
		)
	);
	if ( empty( $ilove_img_wm_admins ) ) {
		WP_CLI::error( 'No administrator user found to run the probe as.' );
	}
	wp_set_current_user( (int) $ilove_img_wm_admins[0] );
}

// No API call can happen: no configured size means a job that is not refused stops at the size validation.
// Backups are forced on so check (d) can prove that none is created. Both apply to this process only.
$ilove_img_wm_site_options = json_decode( (string) get_option( 'iloveimg_options_watermark', '' ), true );
$ilove_img_wm_probe_option = wp_json_encode(
	array_merge(
		is_array( $ilove_img_wm_site_options ) ? $ilove_img_wm_site_options : array(),
		array(
			'iloveimg_field_sizes'  => array(),
			'iloveimg_field_backup' => 'on',
		)
	)
);
add_filter(
	'pre_option_iloveimg_options_watermark',
	static function () use ( $ilove_img_wm_probe_option ) {
		return $ilove_img_wm_probe_option;
	}
);
add_action(
	'ilove_img_wm_completed',
	static function () {
		ilove_img_wm_probe_api_calls( 1 );
	}
);

WP_CLI::log( sprintf( 'Bulk skip probe: attachment %d, user %d, configured sizes emptied and backup forced on for this process only.', $ilove_img_wm_id, get_current_user_id() ) );

$ilove_img_wm_snapshot = ilove_img_wm_probe_snapshot( $ilove_img_wm_id );

try {
	ilove_img_wm_probe_check_guard( $ilove_img_wm_id );
	ilove_img_wm_probe_check_handler( $ilove_img_wm_id );
	ilove_img_wm_probe_check( 'no API call: ilove_img_wm_completed fired 0 times', 0 === ilove_img_wm_probe_api_calls(), ilove_img_wm_probe_api_calls() . ' calls' );
} finally {
	ilove_img_wm_probe_restore_metas( $ilove_img_wm_id, $ilove_img_wm_snapshot );
	delete_option( 'iloveimg_wm_queue_lock' );
	if ( false !== $ilove_img_wm_snapshot['queue_lock'] ) {
		add_option( 'iloveimg_wm_queue_lock', $ilove_img_wm_snapshot['queue_lock'], '', false );
	}
	WP_CLI::log( 'Metas and queue lock restored to their values before the probe.' );
}

ilove_img_wm_probe_finish();
