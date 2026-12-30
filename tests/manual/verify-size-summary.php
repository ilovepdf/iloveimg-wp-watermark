<?php
/**
 * Manual probe: verifies that the per-image size summary matches the detail and reports skipped and failed sizes
 * (change "summary-processed-sizes-count"), through the real Ilove_Img_Wm_Resources readers/renderer and the real
 * Ilove_Img_Wm_Process::watermark() writer.
 *
 * By default no iLoveIMG API call is made and no quota is used: the configured watermark sizes are replaced in this
 * process only (a pre_option filter, nothing is saved) by sizes that cannot reach the API (an unregistered name, and a
 * temporary size WordPress did not generate for the image). Backups are forced off in this process, so no backup file
 * is created. The ilove_img_wm_completed action firing 0 times proves no size was applied (it does not prove no API call).
 *
 * Usage, from the WordPress root (e.g. Local's "Open site shell"):
 *
 *     wp eval-file wp-content/plugins/iloveimg-wp-watermark/tests/manual/verify-size-summary.php <attachment-id>
 *
 * Opt-in (off by default): the all-failed writer path needs the iLoveIMG API to reject a request. It sends ONE
 * request with bogus project keys (authentication fails, no credits are used). Pass the flag after the id, or set
 * the environment variable ILOVE_IMG_WM_PROBE_WITH_API=1 if WP-CLI refuses the unknown flag:
 *
 *     wp eval-file wp-content/plugins/iloveimg-wp-watermark/tests/manual/verify-size-summary.php <attachment-id> --with-api
 *
 * Use a DEDICATED TEST IMAGE. The probe overwrites its watermark/compress/backup metas while it runs and restores them
 * (and the queue lock option, and the temporary image size) in a finally block. It aborts when the attachment is not
 * an accepted image, or when the site's queue lock is held (a job may be running). Each check prints PASS or FAIL and
 * the probe exits with a non-zero code when any check FAILs.
 *
 * Checks (spec requirement in quotes):
 *   (a) "Results stored by previous versions": outcome derivation incl. legacy 1/null/0/false and non-array entries.
 *   (b) "Summary count matches the detail": summary counts and the applied count of the "already watermarked" check.
 *   (c) Rendering: X of Y, skipped/failed span, one row per size with its reason, completion anchor contract, escaping.
 *   (d) "Already-watermarked check uses the same outcome": legacy all-0 is not refused, 1 applied + 1 failed is.
 *   (e) "Every considered size has a recorded outcome" / "No size can be applied": all-skipped writer paths (no API).
 *   (f) Opt-in "All selected sizes fail": the job ends with an error naming the failed size, no meta, no raw API text.
 *   (g) "A file shared by several sizes is processed once": two selected sizes resolving to the same file (forced with
 *       the image_downsize filter, the known size set forced with intermediate_image_sizes): the first gets the outcome
 *       of its call, the second is skipped/shared_file with watermarked null and is not counted as applied. The first
 *       call is made against a closed local port with bogus keys (it fails at once, nothing leaves the machine).
 *   (h) "A job that changed no file leaves no processed marker": an unprocessed image has no marker after a no-write job
 *       that ends in error (all skipped, and the local failing call of (g)); a marker set before the job is kept, and so
 *       is the marker of an image whose result metas already mark it as processed.
 *
 * Runs as the current user (global "wp --user=<id>") or, when that user cannot upload files, as the first
 * administrator.
 *
 * @package Ilove_Img_Wm
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 'Run this file with: wp eval-file <path>' . PHP_EOL );
}

use Iloveimg\Iloveimg;
use Ilove_Img_Wm\Ilove_Img_Wm_Backup;
use Ilove_Img_Wm\Ilove_Img_Wm_Plugin;
use Ilove_Img_Wm\Ilove_Img_Wm_Process;
use Ilove_Img_Wm\Ilove_Img_Wm_Resources;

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
function ilove_img_wm_sizes_probe_check( $label, $ok, $detail = '' ) {
	if ( ! $ok ) {
		ilove_img_wm_sizes_probe_fails( 1 );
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
function ilove_img_wm_sizes_probe_fails( $add = 0 ) {
	static $fails = 0;

	$fails += $add;

	return $fails;
}

/**
 * Number of times ilove_img_wm_completed fired (it fires once per size successfully sent to the API).
 *
 * @param int $add Calls to add.
 * @return int
 */
function ilove_img_wm_sizes_probe_api_calls( $add = 0 ) {
	static $calls = 0;

	$calls += $add;

	return $calls;
}

/**
 * Prints the summary and exits non-zero when any check FAILed.
 *
 * @return void
 */
function ilove_img_wm_sizes_probe_finish() {
	$fails = ilove_img_wm_sizes_probe_fails();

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
function ilove_img_wm_sizes_probe_state_metas() {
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
function ilove_img_wm_sizes_probe_meta_values( $id, $key ) {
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
function ilove_img_wm_sizes_probe_meta( $id, $key ) {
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
function ilove_img_wm_sizes_probe_set_state( $id, array $metas ) {
	foreach ( ilove_img_wm_sizes_probe_state_metas() as $key ) {
		delete_post_meta( $id, $key );
	}

	foreach ( $metas as $key => $value ) {
		update_post_meta( $id, $key, $value );
	}

	wp_cache_delete( $id, 'post_meta' );
}

/**
 * Hash and modification time of every file of the attachment (the original and each generated size).
 *
 * @param int $id Attachment ID.
 * @return array Path => array( sha1, mtime ).
 */
function ilove_img_wm_sizes_probe_file_state( $id ) {
	clearstatcache();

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

	$state = array();
	foreach ( array_unique( $files ) as $path ) {
		$state[ $path ] = is_file( $path ) ? array( sha1_file( $path ), filemtime( $path ) ) : array( '', 0 );
	}

	return $state;
}

/**
 * State metas, queue lock option and files of the attachment.
 *
 * @param int $id Attachment ID.
 * @return array
 */
function ilove_img_wm_sizes_probe_snapshot( $id ) {
	$snapshot = array();

	foreach ( ilove_img_wm_sizes_probe_state_metas() as $key ) {
		$snapshot[ $key ] = ilove_img_wm_sizes_probe_meta_values( $id, $key );
	}

	$snapshot['queue_lock'] = get_option( 'iloveimg_wm_queue_lock', false );
	$snapshot['files']      = ilove_img_wm_sizes_probe_file_state( $id );

	return $snapshot;
}

/**
 * Restores the state metas from a snapshot taken with ilove_img_wm_sizes_probe_snapshot().
 *
 * @param int   $id       Attachment ID.
 * @param array $snapshot The snapshot.
 * @return void
 */
function ilove_img_wm_sizes_probe_restore_metas( $id, array $snapshot ) {
	foreach ( ilove_img_wm_sizes_probe_state_metas() as $key ) {
		delete_post_meta( $id, $key );

		foreach ( (array) ( $snapshot[ $key ] ?? array() ) as $value ) {
			add_post_meta( $id, $key, wp_slash( $value ) );
		}
	}

	wp_cache_delete( $id, 'post_meta' );
}

/**
 * Sets the watermark sizes the job sees as configured (this process only, nothing is saved).
 *
 * @param string[]|null $sizes New sizes, or null to only read the current ones.
 * @return string[]
 */
function ilove_img_wm_sizes_probe_configured_sizes( $sizes = null ) {
	static $current = array( '__ilove_probe_unregistered__' );

	if ( null !== $sizes ) {
		$current = $sizes;
	}

	return $current;
}

/**
 * Runs the real job on the attachment and reports its result.
 *
 * @param int $id Attachment ID.
 * @return array
 */
function ilove_img_wm_sizes_probe_run( $id ) {
	$result = ( new Ilove_Img_Wm_Process() )->watermark( $id );

	return is_array( $result ) ? $result : array( 'error' => true );
}

/**
 * Output of the real detail/summary renderer.
 *
 * @param int $id Attachment ID.
 * @return string
 */
function ilove_img_wm_sizes_probe_render( $id ) {
	ob_start();
	Ilove_Img_Wm_Resources::render_watermark_details( $id );

	return (string) ob_get_clean();
}

/**
 * Labels of the detail rows (second cell of every row).
 *
 * @param string $html Output of the renderer.
 * @return string[]
 */
function ilove_img_wm_sizes_probe_labels( $html ) {
	preg_match_all( '#<td>([^<]*)</td>#', $html, $matches );

	return array_map( 'trim', $matches[1] );
}

/**
 * Visible text of the summary anchor.
 *
 * @param string $html Output of the renderer.
 * @return string
 */
function ilove_img_wm_sizes_probe_anchor_text( $html ) {
	return preg_match( '#<a [^>]*class="[^"]*iloveimg_sizes_watermarked[^"]*"[^>]*>(.*?)</a>#s', $html, $match ) ? trim( preg_replace( '/\s+/', ' ', $match[1] ) ) : '';
}

/**
 * Text of the skipped/failed span, or '' when it is not rendered.
 *
 * @param string $html Output of the renderer.
 * @return string
 */
function ilove_img_wm_sizes_probe_outcome_text( $html ) {
	return preg_match( '#<span class="iloveimg-wm-sizes-outcome">(.*?)</span>#s', $html, $match ) ? trim( $match[1] ) : '';
}

/**
 * Entry in the format the writer stores.
 *
 * @param string   $status      Outcome status.
 * @param string   $reason      Outcome reason.
 * @param int|null $watermarked Legacy key; defaults to 1 when applied and null otherwise.
 * @return array
 */
function ilove_img_wm_sizes_probe_entry( $status, $reason = '', $watermarked = false ) {
	return array(
		'watermarked' => false === $watermarked ? ( 'applied' === $status ? 1 : null ) : $watermarked,
		'status'      => $status,
		'reason'      => $reason,
	);
}

// ---------------------------------------------------------------------------
// Checks
// ---------------------------------------------------------------------------

/**
 * Outcome derivation: Ilove_Img_Wm_Resources::get_size_outcome().
 *
 * @return void
 */
function ilove_img_wm_sizes_probe_check_derivation() {
	$cases = array(
		'new applied'                        => array( ilove_img_wm_sizes_probe_entry( 'applied' ), 'applied', '' ),
		'new applied with a stray reason'    => array( ilove_img_wm_sizes_probe_entry( 'applied', 'api_error' ), 'applied', '' ),
		'new skipped, not selected'          => array( ilove_img_wm_sizes_probe_entry( 'skipped', 'not_selected' ), 'skipped', 'not_selected' ),
		'new skipped, file missing'          => array( ilove_img_wm_sizes_probe_entry( 'skipped', 'file_missing' ), 'skipped', 'file_missing' ),
		'new failed, api error'              => array( ilove_img_wm_sizes_probe_entry( 'failed', 'api_error' ), 'failed', 'api_error' ),
		'new failed with an unknown reason'  => array( ilove_img_wm_sizes_probe_entry( 'failed', '<script>' ), 'failed', '' ),
		'legacy watermarked 1'               => array( array( 'watermarked' => 1 ), 'applied', '' ),
		'legacy watermarked null'            => array( array( 'watermarked' => null ), 'skipped', '' ),
		'legacy watermarked 0'               => array( array( 'watermarked' => 0 ), 'skipped', '' ),
		'legacy watermarked false'           => array( array( 'watermarked' => false ), 'skipped', '' ),
		'legacy entry without keys'          => array( array(), 'skipped', '' ),
		'non-array entry (string)'           => array( 'x', 'skipped', '' ),
		'non-array entry (null)'             => array( null, 'skipped', '' ),
		'unknown status, truthy watermarked' => array( ilove_img_wm_sizes_probe_entry( 'bogus', '', 1 ), 'applied', '' ),
		'unknown status, falsy watermarked'  => array( ilove_img_wm_sizes_probe_entry( 'bogus', '', null ), 'skipped', '' ),
	);

	foreach ( $cases as $label => $case ) {
		$outcome = Ilove_Img_Wm_Resources::get_size_outcome( $case[0] );
		ilove_img_wm_sizes_probe_check( '(a) ' . $label . ' => ' . $case[1] . ( '' !== $case[2] ? '/' . $case[2] : '' ), $case[1] === $outcome['status'] && $case[2] === $outcome['reason'], wp_json_encode( $outcome ) );
	}
}

/**
 * Summary counts and the applied count used by the "already watermarked" check.
 *
 * @param int $id Attachment ID.
 * @return void
 */
function ilove_img_wm_sizes_probe_check_summary( $id ) {
	$zero = array(
		'applied' => 0,
		'skipped' => 0,
		'failed'  => 0,
		'total'   => 0,
	);

	ilove_img_wm_sizes_probe_set_state( $id, array() );
	ilove_img_wm_sizes_probe_check( '(b) no meta: zero summary and 0 watermarked sizes', Ilove_Img_Wm_Resources::get_sizes_summary( $id ) === $zero && 0 === Ilove_Img_Wm_Resources::get_sizes_watermarked( $id ) );

	ilove_img_wm_sizes_probe_set_state( $id, array( 'iloveimg_watermark' => 'not-an-array' ) );
	ilove_img_wm_sizes_probe_check( '(b) non-array meta: zero summary and 0 watermarked sizes', Ilove_Img_Wm_Resources::get_sizes_summary( $id ) === $zero && 0 === Ilove_Img_Wm_Resources::get_sizes_watermarked( $id ) );

	ilove_img_wm_sizes_probe_set_state(
		$id,
		array(
			'iloveimg_watermark' => array(
				'full'         => ilove_img_wm_sizes_probe_entry( 'applied' ),
				'thumbnail'    => ilove_img_wm_sizes_probe_entry( 'applied' ),
				'medium'       => ilove_img_wm_sizes_probe_entry( 'skipped', 'file_missing' ),
				'medium_large' => ilove_img_wm_sizes_probe_entry( 'skipped', 'not_selected' ),
				'large'        => ilove_img_wm_sizes_probe_entry( 'failed', 'api_error' ),
			),
		)
	);
	$summary = Ilove_Img_Wm_Resources::get_sizes_summary( $id );
	ilove_img_wm_sizes_probe_check( '(b) 2 applied, 2 skipped, 1 failed: summary 2/2/1 of 5', 2 === $summary['applied'] && 2 === $summary['skipped'] && 1 === $summary['failed'] && 5 === $summary['total'], wp_json_encode( $summary ) );
	ilove_img_wm_sizes_probe_check( '(b) get_sizes_watermarked() returns the applied count (2)', 2 === Ilove_Img_Wm_Resources::get_sizes_watermarked( $id ) );

	ilove_img_wm_sizes_probe_set_state(
		$id,
		array(
			'iloveimg_watermark' => array(
				'full'      => array( 'watermarked' => 1 ),
				'thumbnail' => array( 'watermarked' => null ),
				'medium'    => array( 'watermarked' => 0 ),
				'large'     => array( 'watermarked' => false ),
			),
		)
	);
	$summary = Ilove_Img_Wm_Resources::get_sizes_summary( $id );
	ilove_img_wm_sizes_probe_check( '(b) legacy 1/null/0/false: 1 applied, 3 skipped of 4 (null/0/false are not counted as applied)', 1 === $summary['applied'] && 3 === $summary['skipped'] && 0 === $summary['failed'] && 4 === $summary['total'], wp_json_encode( $summary ) );
}

/**
 * Rendering: summary text, outcome span, detail rows, completion contract and escaping.
 *
 * @param int $id Attachment ID.
 * @return void
 */
function ilove_img_wm_sizes_probe_check_render( $id ) {
	// Mixed outcomes.
	ilove_img_wm_sizes_probe_set_state(
		$id,
		array(
			'iloveimg_watermark' => array(
				'full'         => ilove_img_wm_sizes_probe_entry( 'applied' ),
				'thumbnail'    => ilove_img_wm_sizes_probe_entry( 'applied' ),
				'medium'       => ilove_img_wm_sizes_probe_entry( 'skipped', 'file_missing' ),
				'medium_large' => ilove_img_wm_sizes_probe_entry( 'skipped', 'not_selected' ),
				'large'        => ilove_img_wm_sizes_probe_entry( 'failed', 'api_error' ),
			),
		)
	);
	$html    = ilove_img_wm_sizes_probe_render( $id );
	$labels  = ilove_img_wm_sizes_probe_labels( $html );
	$applied = count( array_keys( $labels, 'Applied', true ) );
	ilove_img_wm_sizes_probe_check( '(c) mixed: the anchor reads "Watermark applied to 2 of 5 sizes"', 'Watermark applied to 2 of 5 sizes' === ilove_img_wm_sizes_probe_anchor_text( $html ), ilove_img_wm_sizes_probe_anchor_text( $html ) );
	ilove_img_wm_sizes_probe_check( '(c) mixed: the outcome span reads "2 skipped, 1 failed"', '2 skipped, 1 failed' === ilove_img_wm_sizes_probe_outcome_text( $html ), ilove_img_wm_sizes_probe_outcome_text( $html ) );
	ilove_img_wm_sizes_probe_check( '(c) mixed: 5 detail rows, 2 of them "Applied" (the summary numbers equal the rows)', 5 === count( $labels ) && 2 === $applied, wp_json_encode( $labels ) );
	ilove_img_wm_sizes_probe_check(
		'(c) mixed: each row shows its outcome and reason',
		array(
			'Applied',
			'Applied',
			'Skipped: this size has no file',
			'Skipped: not selected in the settings',
			'Failed: the watermark service returned an error',
		) === $labels,
		wp_json_encode( $labels )
	);

	// Completion contract: the anchor keeps the class the JS looks for, the span is a sibling with neither JS substring.
	preg_match( '#<span class="([^"]*)">#', $html, $span_class );
	ilove_img_wm_sizes_probe_check( '(c) the anchor keeps the "thickbox iloveimg_sizes_watermarked" classes', false !== strpos( $html, 'class="thickbox iloveimg_sizes_watermarked"' ) );
	ilove_img_wm_sizes_probe_check( '(c) the outcome span class has neither "iloveimg_sizes_watermarked" nor "iloveimg_watermarking"', isset( $span_class[1] ) && false === strpos( $span_class[1], 'iloveimg_sizes_watermarked' ) && false === strpos( $span_class[1], 'iloveimg_watermarking' ), wp_json_encode( $span_class ) );
	ilove_img_wm_sizes_probe_check( '(c) "iloveimg_watermarking" appears nowhere in the output', false === strpos( $html, 'iloveimg_watermarking' ) );

	// Everything applied.
	ilove_img_wm_sizes_probe_set_state(
		$id,
		array(
			'iloveimg_watermark' => array_fill_keys( array( 'full', 'thumbnail', 'medium', 'medium_large', 'large' ), ilove_img_wm_sizes_probe_entry( 'applied' ) ),
		)
	);
	$html = ilove_img_wm_sizes_probe_render( $id );
	ilove_img_wm_sizes_probe_check( '(c) all applied: "Watermark applied to 5 of 5 sizes" and no skipped/failed span', 'Watermark applied to 5 of 5 sizes' === ilove_img_wm_sizes_probe_anchor_text( $html ) && '' === ilove_img_wm_sizes_probe_outcome_text( $html ) && false === strpos( $html, 'iloveimg-wm-sizes-outcome' ), ilove_img_wm_sizes_probe_anchor_text( $html ) );

	// Singular.
	ilove_img_wm_sizes_probe_set_state( $id, array( 'iloveimg_watermark' => array( 'full' => ilove_img_wm_sizes_probe_entry( 'applied' ) ) ) );
	ilove_img_wm_sizes_probe_check( '(c) one size: "Watermark applied to 1 of 1 size"', 'Watermark applied to 1 of 1 size' === ilove_img_wm_sizes_probe_anchor_text( ilove_img_wm_sizes_probe_render( $id ) ) );

	// Legacy record: 3 sizes with 1, 2 with 0/false.
	ilove_img_wm_sizes_probe_set_state(
		$id,
		array(
			'iloveimg_watermark' => array(
				'full'         => array( 'watermarked' => 1 ),
				'thumbnail'    => array( 'watermarked' => 1 ),
				'medium'       => array( 'watermarked' => 1 ),
				'medium_large' => array( 'watermarked' => 0 ),
				'large'        => array( 'watermarked' => false ),
			),
		)
	);
	$html   = ilove_img_wm_sizes_probe_render( $id );
	$labels = ilove_img_wm_sizes_probe_labels( $html );
	ilove_img_wm_sizes_probe_check( '(c) legacy 3x1 + 2x0/false: "applied to 3 of 5 sizes" and "2 skipped"', 'Watermark applied to 3 of 5 sizes' === ilove_img_wm_sizes_probe_anchor_text( $html ) && '2 skipped' === ilove_img_wm_sizes_probe_outcome_text( $html ), ilove_img_wm_sizes_probe_anchor_text( $html ) . ' / ' . ilove_img_wm_sizes_probe_outcome_text( $html ) );
	ilove_img_wm_sizes_probe_check( '(c) legacy: 3 "Applied" rows and 2 plain "Skipped" rows without a reason', array( 'Applied', 'Applied', 'Applied', 'Skipped', 'Skipped' ) === $labels, wp_json_encode( $labels ) );

	// Escaping.
	ilove_img_wm_sizes_probe_set_state( $id, array( 'iloveimg_watermark' => array( '<b>probe</b>' => ilove_img_wm_sizes_probe_entry( 'applied' ) ) ) );
	$html = ilove_img_wm_sizes_probe_render( $id );
	ilove_img_wm_sizes_probe_check( '(c) a size key containing <b> is printed escaped', false !== strpos( $html, '&lt;b&gt;probe&lt;/b&gt;' ) && false === strpos( $html, '<b>probe' ) );

	// No meta: the details render without rows or fatals.
	ilove_img_wm_sizes_probe_set_state( $id, array() );
	$html = ilove_img_wm_sizes_probe_render( $id );
	ilove_img_wm_sizes_probe_check( '(c) no meta: "Watermark applied to 0 of 0 sizes", no rows', 'Watermark applied to 0 of 0 sizes' === ilove_img_wm_sizes_probe_anchor_text( $html ) && array() === ilove_img_wm_sizes_probe_labels( $html ), ilove_img_wm_sizes_probe_anchor_text( $html ) );
}

/**
 * Skip gate: Ilove_Img_Wm_Process::watermark() refuses an image if and only if one size is applied.
 *
 * @param int $id Attachment ID.
 * @return void
 */
function ilove_img_wm_sizes_probe_check_gate( $id ) {
	// Legacy record where no size has a truthy value: not refused (the job goes on and ends without applying anything).
	ilove_img_wm_sizes_probe_set_state(
		$id,
		array(
			'iloveimg_status_watermark' => 2,
			'iloveimg_watermark'        => array(
				'full'      => array( 'watermarked' => 0 ),
				'thumbnail' => array( 'watermarked' => false ),
				'medium'    => array( 'watermarked' => null ),
			),
		)
	);
	$result = ilove_img_wm_sizes_probe_run( $id );
	ilove_img_wm_sizes_probe_check( '(d) legacy record with no truthy size: not refused as already watermarked', empty( $result['skipped'] ) && true === ( $result['error'] ?? null ), wp_json_encode( array_keys( $result ) ) );

	// 1 applied + 1 failed: refused.
	ilove_img_wm_sizes_probe_set_state(
		$id,
		array(
			'iloveimg_status_watermark' => 2,
			'iloveimg_watermark'        => array(
				'full'  => ilove_img_wm_sizes_probe_entry( 'applied' ),
				'large' => ilove_img_wm_sizes_probe_entry( 'failed', 'api_error' ),
			),
		)
	);
	$before = ilove_img_wm_sizes_probe_snapshot( $id );
	$result = ilove_img_wm_sizes_probe_run( $id );
	ilove_img_wm_sizes_probe_check( '(d) 1 applied + 1 failed: refused (error=false, skipped=true)', false === ( $result['error'] ?? null ) && true === ( $result['skipped'] ?? null ), wp_json_encode( array_keys( $result ) ) );
	ilove_img_wm_sizes_probe_check( '(d) the refusal writes nothing', ilove_img_wm_sizes_probe_snapshot( $id ) === $before );
}

/**
 * Checks shared by every writer run that ends with 0 applied sizes.
 *
 * @param string $label  Scenario label.
 * @param int    $id     Attachment ID.
 * @param array  $result Result of the job.
 * @param array  $files  File state before the job.
 * @return void
 */
function ilove_img_wm_sizes_probe_check_nothing_applied( $label, $id, array $result, array $files ) {
	$message  = (string) ( $result['error_msg'] ?? '' );
	$is_error = true === ( $result['error'] ?? null );
	$status   = (int) ilove_img_wm_sizes_probe_meta( $id, 'iloveimg_status_watermark' );
	$started  = ilove_img_wm_sizes_probe_meta_values( $id, 'iloveimg_watermark_started' );
	$meta     = ilove_img_wm_sizes_probe_meta_values( $id, 'iloveimg_watermark' );
	$lock     = get_option( 'iloveimg_wm_queue_lock', false );

	ilove_img_wm_sizes_probe_check( $label . ': error result with a message', $is_error && '' !== $message && empty( $result['skipped'] ), wp_json_encode( $result ) );
	ilove_img_wm_sizes_probe_check( $label . ': the iloveimg_watermark meta is not written', empty( $meta ) );
	ilove_img_wm_sizes_probe_check( $label . ': status is 0 and the started stamp is gone (the image can be retried)', 0 === $status && empty( $started ) );
	ilove_img_wm_sizes_probe_check( $label . ': no file was modified', ilove_img_wm_sizes_probe_file_state( $id ) === $files );
	ilove_img_wm_sizes_probe_check( $label . ': the queue lock is released', false === $lock );
}

/**
 * Writer paths that end without applying any size and make no API call.
 *
 * @param int $id Attachment ID.
 * @return void
 */
function ilove_img_wm_sizes_probe_check_writer_all_skipped( $id ) {
	$none_applied = __( 'The watermark was not applied: none of the sizes selected in the settings has a file for this image.', 'iloveimg-watermark' );
	$all_sizes    = array_merge( array( 'full' ), get_intermediate_image_sizes() );

	// Selected size is not registered: every size is "not selected".
	ilove_img_wm_sizes_probe_configured_sizes( array( '__ilove_probe_unregistered__' ) );
	ilove_img_wm_sizes_probe_set_state( $id, array() );
	$files   = ilove_img_wm_sizes_probe_file_state( $id );
	$result  = ilove_img_wm_sizes_probe_run( $id );
	$images  = $result['images'] ?? array();
	$message = (string) ( $result['error_msg'] ?? '' );
	ilove_img_wm_sizes_probe_check_nothing_applied( '(e) nothing selected', $id, $result, $files );
	ilove_img_wm_sizes_probe_check( '(e) nothing selected: the error explains that no size could be watermarked', $none_applied === $message, $message );
	ilove_img_wm_sizes_probe_check( '(e) nothing selected: one outcome per considered size (full + intermediate sizes), no size dropped', array_keys( $images ) === $all_sizes, wp_json_encode( array_keys( $images ) ) );

	$expected = ilove_img_wm_sizes_probe_entry( 'skipped', 'not_selected' );
	ilove_img_wm_sizes_probe_check( '(e) nothing selected: every outcome is skipped/not_selected with watermarked null', array_fill_keys( $all_sizes, $expected ) === $images, wp_json_encode( $images ) );

	// A registered size WordPress did not generate for this image, selected: skipped/file_missing, the full image is not processed.
	add_image_size( 'ilove_probe_not_generated', 9000, 9000 );
	$probe_image = wp_get_attachment_image_src( $id, 'ilove_probe_not_generated' );
	ilove_img_wm_sizes_probe_check( '(e) fixture: WordPress returns the full image with no intermediate flag for the temporary size', is_array( $probe_image ) && empty( $probe_image[3] ) );

	ilove_img_wm_sizes_probe_configured_sizes( array( 'ilove_probe_not_generated' ) );
	ilove_img_wm_sizes_probe_set_state( $id, array() );
	$files   = ilove_img_wm_sizes_probe_file_state( $id );
	$result  = ilove_img_wm_sizes_probe_run( $id );
	$images  = $result['images'] ?? array();
	$message = (string) ( $result['error_msg'] ?? '' );
	ilove_img_wm_sizes_probe_check_nothing_applied( '(e) size not generated by WordPress', $id, $result, $files );
	ilove_img_wm_sizes_probe_check( '(e) size not generated: skipped/file_missing, never sent to the API on the full image', ilove_img_wm_sizes_probe_entry( 'skipped', 'file_missing' ) === ( $images['ilove_probe_not_generated'] ?? null ), wp_json_encode( $images['ilove_probe_not_generated'] ?? null ) );
	ilove_img_wm_sizes_probe_check( '(e) size not generated: the other sizes are skipped/not_selected', array() === array_filter( $images, static fn ( $entry, $size ) => 'ilove_probe_not_generated' !== $size && ilove_img_wm_sizes_probe_entry( 'skipped', 'not_selected' ) !== $entry, ARRAY_FILTER_USE_BOTH ) );
	ilove_img_wm_sizes_probe_check( '(e) size not generated: the error explains that no size could be watermarked', $none_applied === $message, $message );

	remove_image_size( 'ilove_probe_not_generated' );
}

/**
 * Opt-in: every selected size fails because the API rejects the request (bogus project keys).
 *
 * @param int $id Attachment ID.
 * @return void
 */
function ilove_img_wm_sizes_probe_check_writer_all_failed( $id ) {
	$bogus_keys = static function () {
		return 'probe_public_key#probe_secret_key';
	};
	add_filter( 'pre_option_iloveimg_proyect', $bogus_keys );

	ilove_img_wm_sizes_probe_configured_sizes( array( 'full' ) );
	ilove_img_wm_sizes_probe_set_state( $id, array() );
	$files = ilove_img_wm_sizes_probe_file_state( $id );

	try {
		$result = ilove_img_wm_sizes_probe_run( $id );
	} finally {
		remove_filter( 'pre_option_iloveimg_proyect', $bogus_keys );
	}

	$neutral = array(
		__( 'Check your plugin credentials. If you deleted a project in your iLoveAPI account, try switching projects to correctly store your API keys.', 'iloveimg-watermark' ),
		__( 'This image could not be watermarked. Please try again; if it keeps happening, re-upload the image.', 'iloveimg-watermark' ),
	);
	$message = (string) ( $result['error_msg'] ?? '' );
	$entry   = $result['images']['full'] ?? null;

	ilove_img_wm_sizes_probe_check_nothing_applied( '(f) all selected sizes fail', $id, $result, $files );
	ilove_img_wm_sizes_probe_check( '(f) the size is recorded as failed/api_error with only the shared keys (no raw API text stored)', ilove_img_wm_sizes_probe_entry( 'failed', 'api_error' ) === $entry, wp_json_encode( $entry ) );
	ilove_img_wm_sizes_probe_check( '(f) the error names the failed size and ends with a neutral message', 0 === strpos( $message, 'The watermark could not be applied. Failed sizes: full.' ) && in_array( trim( substr( $message, strlen( 'The watermark could not be applied. Failed sizes: full.' ) ) ), $neutral, true ), $message );
}

/**
 * Runs the job with every API call failing at once: bogus keys and the API start server pointed at a closed local port.
 * Nothing leaves the machine and no quota is used. The previous start server is restored in a finally block.
 *
 * @param int $id Attachment ID.
 * @return array
 */
function ilove_img_wm_sizes_probe_run_offline( $id ) {
	$bogus_keys = static function () {
		return 'probe_public_key#probe_secret_key';
	};
	$server     = Iloveimg::getStartServer();

	add_filter( 'pre_option_iloveimg_proyect', $bogus_keys );
	Iloveimg::setStartServer( 'http://127.0.0.1:9' );

	try {
		return ilove_img_wm_sizes_probe_run( $id );
	} finally {
		Iloveimg::setStartServer( $server );
		remove_filter( 'pre_option_iloveimg_proyect', $bogus_keys );
	}
}

/**
 * Forces the intermediate size set and makes the given sizes resolve to one shared file (this process only).
 *
 * @param int      $id    Attachment ID.
 * @param string[] $known Intermediate sizes WordPress reports.
 * @param string[] $alias Sizes that resolve to the attachment's own file as if it were an intermediate file.
 * @return callable[] The filters to hand to ilove_img_wm_sizes_probe_remove_size_filters().
 */
function ilove_img_wm_sizes_probe_add_size_filters( $id, array $known, array $alias ) {
	$sizes_filter = static function () use ( $known, $alias ) {
		return array_values( array_unique( array_merge( $known, $alias ) ) );
	};
	$meta         = wp_get_attachment_metadata( $id );
	$width        = is_array( $meta ) && ! empty( $meta['width'] ) ? (int) $meta['width'] : 0;
	$height       = is_array( $meta ) && ! empty( $meta['height'] ) ? (int) $meta['height'] : 0;
	$url          = (string) wp_get_attachment_url( $id );
	$alias_filter = static function ( $out, $attachment_id, $size ) use ( $id, $alias, $url, $width, $height ) {
		if ( $id === (int) $attachment_id && is_string( $size ) && in_array( $size, $alias, true ) ) {
			return array( $url, $width, $height, true );
		}

		return $out;
	};

	add_filter( 'intermediate_image_sizes', $sizes_filter );
	add_filter( 'image_downsize', $alias_filter, 10, 3 );

	return array( $sizes_filter, $alias_filter );
}

/**
 * Removes the filters added by ilove_img_wm_sizes_probe_add_size_filters().
 *
 * @param callable[] $filters Return value of ilove_img_wm_sizes_probe_add_size_filters().
 * @return void
 */
function ilove_img_wm_sizes_probe_remove_size_filters( array $filters ) {
	remove_filter( 'intermediate_image_sizes', $filters[0] );
	remove_filter( 'image_downsize', $filters[1], 10 );
}

/**
 * Two sizes that resolve to the same file: the file is sent once, the second size is skipped as shared.
 *
 * @param int $id Attachment ID.
 * @return void
 */
function ilove_img_wm_sizes_probe_check_shared_file( $id ) {
	$sizes   = array( 'ilove_probe_shared_a', 'ilove_probe_shared_b' );
	$filters = ilove_img_wm_sizes_probe_add_size_filters( $id, array( 'thumbnail' ), $sizes );

	try {
		ilove_img_wm_sizes_probe_configured_sizes( $sizes );
		ilove_img_wm_sizes_probe_set_state( $id, array() );
		$files   = ilove_img_wm_sizes_probe_file_state( $id );
		$result  = ilove_img_wm_sizes_probe_run_offline( $id );
		$images  = $result['images'] ?? array();
		$message = (string) ( $result['error_msg'] ?? '' );

		ilove_img_wm_sizes_probe_check( '(g) fixture: both sizes resolve to the same file, with the known size set forced', array( 'full', 'thumbnail', 'ilove_probe_shared_a', 'ilove_probe_shared_b' ) === array_keys( $images ), wp_json_encode( array_keys( $images ) ) );
		ilove_img_wm_sizes_probe_check( '(g) the first size gets the outcome of its call (failed/api_error)', ilove_img_wm_sizes_probe_entry( 'failed', 'api_error' ) === ( $images['ilove_probe_shared_a'] ?? null ), wp_json_encode( $images['ilove_probe_shared_a'] ?? null ) );
		ilove_img_wm_sizes_probe_check( '(g) the second size is skipped/shared_file with watermarked null', ilove_img_wm_sizes_probe_entry( 'skipped', 'shared_file' ) === ( $images['ilove_probe_shared_b'] ?? null ), wp_json_encode( $images['ilove_probe_shared_b'] ?? null ) );
		ilove_img_wm_sizes_probe_check( '(g) the file was sent once: only the first size is reported as failed (no retry for the alias)', 0 === strpos( $message, 'The watermark could not be applied. Failed sizes: ilove_probe_shared_a.' ), $message );
		ilove_img_wm_sizes_probe_check_nothing_applied( '(g) shared file', $id, $result, $files );

		// The stored outcomes, read back through the readers, never count the shared size as applied.
		ilove_img_wm_sizes_probe_set_state( $id, array( 'iloveimg_watermark' => $images ) );
		$summary = Ilove_Img_Wm_Resources::get_sizes_summary( $id );
		$labels  = ilove_img_wm_sizes_probe_labels( ilove_img_wm_sizes_probe_render( $id ) );
		ilove_img_wm_sizes_probe_check( '(g) summary: 0 applied, 3 skipped, 1 failed of 4 (the shared size is not applied)', 0 === $summary['applied'] && 3 === $summary['skipped'] && 1 === $summary['failed'] && 4 === $summary['total'], wp_json_encode( $summary ) );
		ilove_img_wm_sizes_probe_check( '(g) the detail row of the shared size reads "Skipped: same file as another size"', in_array( 'Skipped: same file as another size', $labels, true ), wp_json_encode( $labels ) );
	} finally {
		ilove_img_wm_sizes_probe_remove_size_filters( $filters );
	}
}

/**
 * Processed marker after a job that ends in error without writing any file.
 *
 * @param int $id Attachment ID.
 * @return void
 */
function ilove_img_wm_sizes_probe_check_marker( $id ) {
	$sizes   = array( 'ilove_probe_shared_a', 'ilove_probe_shared_b' );
	$filters = ilove_img_wm_sizes_probe_add_size_filters( $id, array( 'thumbnail' ), $sizes );

	try {
		// Unprocessed image, the job ends with nothing applied and no file written (all skipped).
		ilove_img_wm_sizes_probe_configured_sizes( array( '__ilove_probe_unregistered__' ) );
		ilove_img_wm_sizes_probe_set_state( $id, array() );
		$result = ilove_img_wm_sizes_probe_run( $id );
		ilove_img_wm_sizes_probe_check( '(h) fixture: unprocessed image, all-skipped job ends in error', true === ( $result['error'] ?? null ) && ! Ilove_Img_Wm_Backup::is_processed( $id ), wp_json_encode( $result ) );
		ilove_img_wm_sizes_probe_check( '(h) unprocessed image, all skipped: no processed marker afterwards', array() === ilove_img_wm_sizes_probe_meta_values( $id, Ilove_Img_Wm_Backup::PROCESSED_META ) );

		// Unprocessed image, the only call fails before any file is written.
		ilove_img_wm_sizes_probe_configured_sizes( $sizes );
		ilove_img_wm_sizes_probe_set_state( $id, array() );
		$files  = ilove_img_wm_sizes_probe_file_state( $id );
		$result = ilove_img_wm_sizes_probe_run_offline( $id );
		ilove_img_wm_sizes_probe_check( '(h) unprocessed image, failed call: the job ends in error and no file changed', true === ( $result['error'] ?? null ) && ilove_img_wm_sizes_probe_file_state( $id ) === $files, wp_json_encode( $result ) );
		ilove_img_wm_sizes_probe_check( '(h) unprocessed image, failed call: no processed marker afterwards', array() === ilove_img_wm_sizes_probe_meta_values( $id, Ilove_Img_Wm_Backup::PROCESSED_META ) );
		ilove_img_wm_sizes_probe_check( '(h) the rollback never creates a backup record', array() === ilove_img_wm_sizes_probe_meta_values( $id, Ilove_Img_Wm_Backup::RECORD_META ) );

		// Marker set before the job: kept.
		ilove_img_wm_sizes_probe_set_state( $id, array( Ilove_Img_Wm_Backup::PROCESSED_META => 1 ) );
		$result = ilove_img_wm_sizes_probe_run_offline( $id );
		ilove_img_wm_sizes_probe_check( '(h) marker set before the job: the job ends in error and the marker is kept', true === ( $result['error'] ?? null ) && array( '1' ) === array_map( 'strval', ilove_img_wm_sizes_probe_meta_values( $id, Ilove_Img_Wm_Backup::PROCESSED_META ) ), wp_json_encode( $result ) );

		// Image already counted as processed by a result meta (no marker): the job leaves the marker it set.
		ilove_img_wm_sizes_probe_set_state( $id, array( 'iloveimg_compress' => array( 'full' => array( 'compressed' => 1 ) ) ) );
		$result = ilove_img_wm_sizes_probe_run_offline( $id );
		ilove_img_wm_sizes_probe_check( '(h) image processed per its result metas: the job ends in error and the marker is kept', true === ( $result['error'] ?? null ) && array( '1' ) === array_map( 'strval', ilove_img_wm_sizes_probe_meta_values( $id, Ilove_Img_Wm_Backup::PROCESSED_META ) ), wp_json_encode( $result ) );

		// The helper itself deletes only the marker.
		ilove_img_wm_sizes_probe_set_state(
			$id,
			array(
				Ilove_Img_Wm_Backup::PROCESSED_META => 1,
				'iloveimg_watermark'                => array( 'full' => ilove_img_wm_sizes_probe_entry( 'applied' ) ),
			)
		);
		Ilove_Img_Wm_Backup::unmark_processed( $id );
		ilove_img_wm_sizes_probe_check( '(h) unmark_processed() deletes only the marker', array() === ilove_img_wm_sizes_probe_meta_values( $id, Ilove_Img_Wm_Backup::PROCESSED_META ) && 1 === count( ilove_img_wm_sizes_probe_meta_values( $id, 'iloveimg_watermark' ) ) );
	} finally {
		ilove_img_wm_sizes_probe_remove_size_filters( $filters );
	}
}

// ---------------------------------------------------------------------------
// Arguments and bootstrap
// ---------------------------------------------------------------------------

$ilove_img_wm_args     = ( isset( $args ) && is_array( $args ) ) ? array_values( $args ) : array();
$ilove_img_wm_assoc    = ( isset( $assoc_args ) && is_array( $assoc_args ) ) ? $assoc_args : array();
$ilove_img_wm_with_api = in_array( '--with-api', $ilove_img_wm_args, true ) || isset( $ilove_img_wm_assoc['with-api'] ) || '1' === getenv( 'ILOVE_IMG_WM_PROBE_WITH_API' );
$ilove_img_wm_args     = array_values( array_diff( $ilove_img_wm_args, array( '--with-api' ) ) );

if ( 1 !== count( $ilove_img_wm_args ) || ! ctype_digit( (string) $ilove_img_wm_args[0] ) || (int) $ilove_img_wm_args[0] < 1 ) {
	WP_CLI::error( 'Usage: wp eval-file <this file> <attachment-id> [--with-api]. See the file header.' );
}

$ilove_img_wm_id = (int) $ilove_img_wm_args[0];

if ( 'attachment' !== get_post_type( $ilove_img_wm_id ) || ! in_array( get_post_mime_type( $ilove_img_wm_id ), Ilove_Img_Wm_Plugin::$accepted_file_format, true ) ) {
	WP_CLI::error( sprintf( 'Attachment %d does not exist or is not an accepted image (%s).', $ilove_img_wm_id, implode( ', ', Ilove_Img_Wm_Plugin::$accepted_file_format ) ) );
}

if ( false !== get_option( 'iloveimg_wm_queue_lock', false ) ) {
	WP_CLI::error( 'The watermark queue lock is held (a job may be running). Run the probe when the site is idle.' );
}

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

// The configured sizes come from the probe; backups are forced off so no backup file is created. This process only.
$ilove_img_wm_site_options = json_decode( (string) get_option( 'iloveimg_options_watermark', '' ), true );
add_filter(
	'pre_option_iloveimg_options_watermark',
	static function () use ( $ilove_img_wm_site_options ) {
		$options = is_array( $ilove_img_wm_site_options ) ? $ilove_img_wm_site_options : array();
		unset( $options['iloveimg_field_backup'] );
		$options['iloveimg_field_sizes'] = ilove_img_wm_sizes_probe_configured_sizes();

		return wp_json_encode( $options );
	}
);
add_filter(
	'pre_option_iloveimg_options_compress',
	static function () {
		return '{}';
	}
);
add_action(
	'ilove_img_wm_completed',
	static function () {
		ilove_img_wm_sizes_probe_api_calls( 1 );
	}
);

WP_CLI::log( sprintf( 'Size summary probe: attachment %d, user %d, configured sizes replaced and backup forced off for this process only. API opt-in: %s.', $ilove_img_wm_id, get_current_user_id(), $ilove_img_wm_with_api ? 'ON (one request with bogus keys)' : 'off' ) );

$ilove_img_wm_snapshot     = ilove_img_wm_sizes_probe_snapshot( $ilove_img_wm_id );
$ilove_img_wm_start_server = Iloveimg::getStartServer();

try {
	ilove_img_wm_sizes_probe_check_derivation();
	ilove_img_wm_sizes_probe_check_summary( $ilove_img_wm_id );
	ilove_img_wm_sizes_probe_check_render( $ilove_img_wm_id );
	ilove_img_wm_sizes_probe_check_gate( $ilove_img_wm_id );
	ilove_img_wm_sizes_probe_check_writer_all_skipped( $ilove_img_wm_id );
	ilove_img_wm_sizes_probe_check_shared_file( $ilove_img_wm_id );
	ilove_img_wm_sizes_probe_check_marker( $ilove_img_wm_id );

	if ( $ilove_img_wm_with_api ) {
		ilove_img_wm_sizes_probe_check_writer_all_failed( $ilove_img_wm_id );
	} else {
		WP_CLI::log( 'SKIP (f) all selected sizes fail: needs --with-api (one request to the iLoveIMG API with bogus keys).' );
	}

	ilove_img_wm_sizes_probe_check( 'no size reached a successful API call: ilove_img_wm_completed fired 0 times', 0 === ilove_img_wm_sizes_probe_api_calls(), ilove_img_wm_sizes_probe_api_calls() . ' calls' );
} finally {
	remove_image_size( 'ilove_probe_not_generated' );
	Iloveimg::setStartServer( $ilove_img_wm_start_server );
	ilove_img_wm_sizes_probe_restore_metas( $ilove_img_wm_id, $ilove_img_wm_snapshot );
	delete_option( 'iloveimg_wm_queue_lock' );
	if ( false !== $ilove_img_wm_snapshot['queue_lock'] ) {
		add_option( 'iloveimg_wm_queue_lock', $ilove_img_wm_snapshot['queue_lock'], '', false );
	}
	WP_CLI::log( 'Metas and queue lock restored to their values before the probe.' );
}

ilove_img_wm_sizes_probe_finish();
