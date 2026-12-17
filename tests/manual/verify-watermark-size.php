<?php
/**
 * Manual probe: measures the width percentage at which the iLoveIMG API places image and
 * text watermarks under rotation, to characterise Defect 1 (rotation oversize) and, after
 * the fix, to verify the rotation-invariant size is restored.
 *
 * Runs a 2×2×2 matrix of real API watermark tasks:
 *   {IMAGE overlay, TEXT overlay} × {landscape 1920×1080, portrait 1080×1920 white target}
 *                                 × {rotation 0°, rotation 90°}
 *
 * For every cell the script bakes the overlay through the PRODUCTION path:
 *   $overlay_obj->style( $base_gd, $target_width_px, $rotation_degrees, 100 )
 * where $target_width_px = round( image_width × 25 / 100 ).  The styled PNG is then sent to
 * the API with rotation=0 — rotation is already baked.
 *
 * PRE mode sends width_percent=25 (raw) for every cell, which reproduces / characterises
 * Defect 1: at 90° the baked overlay is narrow+tall so the API blows up the height.
 *
 * POST mode applies the same width_percent compensation as Process::style_overlay() (T3′ fix):
 *   width_percent = max( 1, round( 25 × bbox_w / max( bbox_w, bbox_h ) ) )
 * where bbox_w × bbox_h are the STYLED/ROTATED overlay dimensions.  This is a true
 * regression test of the production fix: at 90° the compensated value keeps the long edge
 * at ≈25 % of image width, restoring the rotation-invariant size.
 *
 * The desired invariant: for a given type+orientation the watermark's LONG EDGE renders at
 * ≈25 % of the image WIDTH at both 0° and 90°.  Defect 1 breaks this for rotated overlays
 * because scale_to_width() runs before rotate(), so the baked overlay is narrow+tall at 90°;
 * the API then scales that narrow width up to 25 % of image width, blowing up the height.
 *
 * Usage, from the WordPress root (e.g. Local's "Open site shell"):
 *
 *     # PRE (default): 0° cells asserted ≈25 %; 90° cells measured only (characterises Defect 1):
 *     wp eval-file wp-content/plugins/iloveimg-wp-watermark/tests/manual/verify-watermark-size.php
 *
 *     # POST (positional arg): all 8 cells asserted ≈25 %:
 *     wp eval-file wp-content/plugins/iloveimg-wp-watermark/tests/manual/verify-watermark-size.php post
 *
 *     # POST (env var, PowerShell):
 *     $env:ILOVE_WM_MODE="post"; wp eval-file wp-content/plugins/iloveimg-wp-watermark/tests/manual/verify-watermark-size.php
 *
 *     # POST (env var, bash):
 *     ILOVE_WM_MODE=post wp eval-file wp-content/plugins/iloveimg-wp-watermark/tests/manual/verify-watermark-size.php
 *
 * NOTE: `-- --mode=post` does NOT work because WP-CLI rejects unknown --flags before the script
 * runs ("Error: Parameter errors: unknown --mode parameter"). Use the positional arg or env var.
 *
 * CONSUMES UP TO 8 WATERMARK TASKS from the account quota (one per cell).
 * Nothing is written to the Media Library; all temp files are cleaned in a finally block.
 *
 * Exits with code 1 if any asserted check fails.
 *
 * @package Ilove_Img_Wm
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 'Run this file with: wp eval-file <path>' . PHP_EOL );
}

use Ilove_Img_Wm\Ilove_Img_Wm_Overlay;
use Iloveimg\Element;
use Iloveimg\Iloveimg;
use Iloveimg\WatermarkImageTask;

// ---------------------------------------------------------------------------
// Helpers (mirror verify-api-client-version.php conventions exactly)
// ---------------------------------------------------------------------------

/**
 * Prints a line to the terminal and, for errors, stops with exit code 1.
 *
 * @param string $message Text to print.
 * @param bool   $fail    Whether to stop the script with a failure.
 */
function ilove_img_wm_verify_out( $message, $fail = false ) {
	fwrite( $fail ? STDERR : STDOUT, $message . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

	if ( $fail ) {
		exit( 1 );
	}
}

/**
 * Records an exact-equality check result and prints it.
 *
 * @param string $label    What is being checked.
 * @param mixed  $actual   Value observed.
 * @param mixed  $expected Value required.
 * @return bool Whether the check passed.
 */
function ilove_img_wm_verify_check( $label, $actual, $expected ) {
	$passed = $actual === $expected;

	ilove_img_wm_verify_out( sprintf( '[%s] %s: %s', $passed ? 'OK' : 'FAIL', $label, var_export( $actual, true ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export

	if ( ! $passed ) {
		ilove_img_wm_verify_out( sprintf( '       expected: %s', var_export( $expected, true ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
	}

	return $passed;
}

/**
 * Records a numeric range check result and prints it.
 *
 * @param string $label     What is being checked.
 * @param float  $actual    Value observed.
 * @param float  $expected  Centre of the expected range.
 * @param float  $tolerance Acceptable deviation (±) from $expected.
 * @return bool Whether the check passed.
 */
function ilove_img_wm_verify_check_pct( $label, $actual, $expected, $tolerance ) {
	$passed = abs( $actual - $expected ) <= $tolerance;

	ilove_img_wm_verify_out(
		sprintf(
			'[%s] %s: %.1f %% (expected %.1f %% ± %.1f)',
			$passed ? 'OK' : 'FAIL',
			$label,
			$actual,
			$expected,
			$tolerance
		)
	);

	return $passed;
}

/**
 * Reads the active iLoveIMG project keys the same way Ilove_Img_Wm_Process does.
 *
 * @return array{0: string, 1: string} [public_key, secret_key]; empty strings if none stored.
 */
function ilove_img_wm_verify_project_keys() {
	if ( get_option( 'iloveimg_proyect' ) ) {
		$proyect = explode( '#', (string) get_option( 'iloveimg_proyect' ) );
		return array( $proyect[0], $proyect[1] ?? '' );
	}

	if ( get_option( 'iloveimg_account' ) ) {
		$account = json_decode( (string) get_option( 'iloveimg_account' ), true );
		if ( isset( $account['projects'][0]['public_key'], $account['projects'][0]['secret_key'] ) ) {
			return array( $account['projects'][0]['public_key'], $account['projects'][0]['secret_key'] );
		}
	}

	return array( '', '' );
}

/**
 * Writes a white true-colour PNG of the given dimensions to $path.
 *
 * @param string $path   Destination file path.
 * @param int    $width  Width in pixels.
 * @param int    $height Height in pixels.
 */
function ilove_img_wm_verify_make_white_png( $path, $width, $height ) {
	$img = imagecreatetruecolor( $width, $height );
	imagefilledrectangle( $img, 0, 0, $width - 1, $height - 1, imagecolorallocate( $img, 255, 255, 255 ) );
	imagepng( $img, $path );
	imagedestroy( $img );
}

/**
 * Creates a pure-red (#FF0000) GdImage of the given dimensions and returns it (not saved).
 *
 * @param int $width  Width in pixels.
 * @param int $height Height in pixels.
 * @return \GdImage
 */
function ilove_img_wm_verify_make_red_gd( $width, $height ) {
	$img = imagecreatetruecolor( $width, $height );
	imagefilledrectangle( $img, 0, 0, $width - 1, $height - 1, imagecolorallocate( $img, 255, 0, 0 ) );
	return $img;
}

/**
 * Runs one real watermark task against api.iloveimg.com and measures the red bounding box of
 * the overlay as width+height in pixels and as percentages of output dimensions.
 * Consumes one API quota task.
 *
 * The overlay PNG is uploaded with the given width_percent, rotation=0, gravity=Center.
 * After download the output bytes are decoded with GD and all pixels are scanned for the red
 * bounding box (tolerance: r>200, g<60, b<60) to absorb JPEG/PNG resampling artefacts.
 *
 * @param string $public_key    Project public key.
 * @param string $secret_key    Project secret key.
 * @param string $target_path   Path to the target image (the image to watermark).
 * @param string $overlay_path  Path to the styled overlay PNG (rotation already baked in).
 * @param int    $width_percent width_percent sent to the API Element (25 = raw; compensated
 *                              value in post mode mirrors Process::style_overlay() formula).
 *
 * @return array{red_w: int, red_h: int, output_width: int, output_height: int, error: string|null}
 */
function ilove_img_wm_verify_wm_cell( string $public_key, string $secret_key, string $target_path, string $overlay_path, int $width_percent = 25 ): array {
	$result = array(
		'red_w'         => 0,
		'red_h'         => 0,
		'output_width'  => 0,
		'output_height' => 0,
		'error'         => null,
	);

	try {
		$task = new WatermarkImageTask( $public_key, $secret_key );
		$task->addFile( $target_path );
		$overlay_file = $task->addFile( $overlay_path );
		$task->addElement(
			// @phpstan-ignore-next-line argument.type -- SDK addElement() stub types $element as null; passing a real Element is correct usage in this manual test
			new Element(
				array(
					'type'                          => 'image',
					'server_filename'               => $overlay_file->getServerFilename(),
					'gravity'                       => 'Center',
					'width_percent'                 => $width_percent,
					'rotation'                      => 0, // Rotation is already baked into the PNG by style().
					'mosaic'                        => false,
					'vertical_adjustment_percent'   => 2,
					'horizontal_adjustment_percent' => 2,
				)
			)
		);

		$task->execute();

		// blob() performs the real download without writing to disk.
		$bytes = $task->blob();

		if ( ! is_string( $bytes ) || '' === $bytes ) {
			$result['error'] = 'Empty blob returned from API.';
			return $result;
		}

		// Dump raw API bytes to a persistent file for visual inspection.
		$dump_path = get_temp_dir() . 'ilove-wm-probe-output-' . md5( $target_path . $overlay_path ) . '.png';
		file_put_contents( $dump_path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		ilove_img_wm_verify_out( '  Dump: ' . $dump_path );

		// Decode the output image and scan every pixel for the red bounding box.
		$img = imagecreatefromstring( $bytes );
		if ( false === $img ) {
			$result['error'] = 'Could not decode API output as an image (imagecreatefromstring failed).';
			return $result;
		}

		// Palette-indexed PNGs (common for synthetic 2–3 colour images) return a palette
		// index from imagecolorat(), not a packed RGB value.  Convert to truecolor first
		// so the r/g/b bit-shift math in the scan loop is correct.
		if ( ! imageistruecolor( $img ) ) {
			imagepalettetotruecolor( $img );
		}

		$output_width  = imagesx( $img );
		$output_height = imagesy( $img );
		$min_x         = $output_width;
		$max_x         = -1;
		$min_y         = $output_height;
		$max_y         = -1;

		for ( $y = 0; $y < $output_height; $y++ ) {
			for ( $x = 0; $x < $output_width; $x++ ) {
				$color = imagecolorat( $img, $x, $y );
				$r     = ( $color >> 16 ) & 0xFF;
				$g     = ( $color >> 8 ) & 0xFF;
				$b     = $color & 0xFF;
				if ( $r > 200 && $g < 60 && $b < 60 ) {
					if ( $x < $min_x ) {
						$min_x = $x;
					}
					if ( $x > $max_x ) {
						$max_x = $x;
					}
					if ( $y < $min_y ) {
						$min_y = $y;
					}
					if ( $y > $max_y ) {
						$max_y = $y;
					}
				}
			}
		}
		imagedestroy( $img );

		if ( $max_x < 0 ) {
			$result['error'] = 'No red pixels found in API output (overlay may not have rendered).';
			return $result;
		}

		$result['red_w']         = $max_x - $min_x + 1;
		$result['red_h']         = $max_y - $min_y + 1;
		$result['output_width']  = $output_width;
		$result['output_height'] = $output_height;

	} catch ( Exception $e ) {
		$result['error'] = get_class( $e ) . ': ' . $e->getMessage();
	}

	return $result;
}

// ---------------------------------------------------------------------------
// Verify GD is available (required to create target/overlay images and scan output)
// ---------------------------------------------------------------------------

if ( ! function_exists( 'imagecreatetruecolor' ) ) {
	ilove_img_wm_verify_out( 'GD extension is required for this probe. Enable it and re-run.', true );
}

// ---------------------------------------------------------------------------
// Resolve mode: pre (default) or post.
//
// Precedence (highest to lowest):
// 1. Env var ILOVE_WM_MODE=pre|post        (works in all runners)
// 2. Positional arg via $args array         (wp eval-file <file> post)
// 3. --mode=pre|post in $_SERVER['argv']    (harmless fallback for other runners;
// does NOT work under wp eval-file — WP-CLI rejects unknown --flags before
// the script runs with "unknown --mode parameter")
// ---------------------------------------------------------------------------

$ilove_img_wm_mode = 'pre';

// 1. Environment variable (highest priority).
$ilove_img_wm_env_mode = getenv( 'ILOVE_WM_MODE' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- CLI env var, not an HTTP input.
if ( 'post' === $ilove_img_wm_env_mode || 'pre' === $ilove_img_wm_env_mode ) {
	$ilove_img_wm_mode = $ilove_img_wm_env_mode;
}

// 2. Positional $args array exposed by wp eval-file (e.g. `wp eval-file <file> post`).
if ( isset( $args ) && is_array( $args ) ) {
	if ( in_array( 'post', $args, true ) ) {
		$ilove_img_wm_mode = 'post';
	} elseif ( in_array( 'pre', $args, true ) ) {
		$ilove_img_wm_mode = 'pre';
	}
}

// 3. --mode=pre|post in argv (fallback; will not fire under wp eval-file).
foreach ( (array) ( $_SERVER['argv'] ?? array() ) as $ilove_img_wm_argv_val ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- CLI argv is not an HTTP input; wp_unslash/sanitize_text_field are not applicable.
	if ( preg_match( '/^--mode=(pre|post)$/', (string) $ilove_img_wm_argv_val, $ilove_img_wm_argv_m ) ) {
		$ilove_img_wm_mode = $ilove_img_wm_argv_m[1];
		break;
	}
}

// ---------------------------------------------------------------------------
// Project keys
// ---------------------------------------------------------------------------

list( $ilove_img_wm_public_key, $ilove_img_wm_secret_key ) = ilove_img_wm_verify_project_keys();

if ( empty( $ilove_img_wm_public_key ) || empty( $ilove_img_wm_secret_key ) ) {
	ilove_img_wm_verify_out( 'No iLoveIMG project keys stored. Log in and select a project before running this check.', true );
}

// ---------------------------------------------------------------------------
// Check whether imagerotate is available (used by Ilove_Img_Wm_Overlay::rotate())
// ---------------------------------------------------------------------------

$ilove_img_wm_can_rotate = function_exists( 'imagerotate' );
if ( ! $ilove_img_wm_can_rotate ) {
	ilove_img_wm_verify_out( 'WARNING: imagerotate() is unavailable — GD rotation is a no-op on this server.' );
	ilove_img_wm_verify_out( '         The 90° cells will show the same layout as 0° cells; the defect cannot be observed here.' );
}

// ---------------------------------------------------------------------------
// Intro
// ---------------------------------------------------------------------------

ilove_img_wm_verify_out( 'Watermark sizing probe (rotation gate)' );
ilove_img_wm_verify_out( '  mode        : ' . $ilove_img_wm_mode . ' (pre = 0° cells asserted; 90° cells measured only; post = all 8 cells asserted)' );
ilove_img_wm_verify_out( '  scale target: 25 % (width_percent=25, baked target_width = round(img_width × 25/100))' );
ilove_img_wm_verify_out( '  invariant   : long-edge-as-%-of-image-width ≈ 25 % (± 3 pp) for all cells' );
ilove_img_wm_verify_out( '  tolerance   : ±3 percentage points' );
ilove_img_wm_verify_out( '  quota cost  : up to 8 watermark tasks' . PHP_EOL );

// ---------------------------------------------------------------------------
// 2×2×2 matrix: create temp files, run cells, clean up in finally
// ---------------------------------------------------------------------------

$ilove_img_wm_temp_files = array();
$ilove_img_wm_cells      = array();

// The static Iloveimg class is shared with iloveimg-wp-compress; use the SDK-native "v"
// for all task requests and restore the original value afterwards.
$ilove_img_wm_branded = Iloveimg::getClientVersion();
Iloveimg::setClientVersion( null );

try {
	// Target images.
	$ilove_img_wm_landscape    = (string) tempnam( get_temp_dir(), 'ilove-wm-verify-' ) . '.png';
	$ilove_img_wm_portrait     = (string) tempnam( get_temp_dir(), 'ilove-wm-verify-' ) . '.png';
	$ilove_img_wm_temp_files[] = $ilove_img_wm_landscape;
	$ilove_img_wm_temp_files[] = $ilove_img_wm_portrait;

	ilove_img_wm_verify_make_white_png( $ilove_img_wm_landscape, 1920, 1080 );
	ilove_img_wm_verify_make_white_png( $ilove_img_wm_portrait, 1080, 1920 );

	$ilove_img_wm_overlay_obj = new Ilove_Img_Wm_Overlay();

	// Build the 2×2×2 matrix descriptor (no GD resources yet — created per cell below).
	$ilove_img_wm_matrix = array(
		array(
			'label'       => 'IMAGE / landscape (1920×1080) / rot=0°',
			'type'        => 'image',
			'orientation' => 'landscape',
			'img_width'   => 1920,
			'img_height'  => 1080,
			'target'      => $ilove_img_wm_landscape,
			'rotation'    => 0,
		),
		array(
			'label'       => 'IMAGE / landscape (1920×1080) / rot=90°',
			'type'        => 'image',
			'orientation' => 'landscape',
			'img_width'   => 1920,
			'img_height'  => 1080,
			'target'      => $ilove_img_wm_landscape,
			'rotation'    => 90,
		),
		array(
			'label'       => 'IMAGE / portrait (1080×1920) / rot=0°',
			'type'        => 'image',
			'orientation' => 'portrait',
			'img_width'   => 1080,
			'img_height'  => 1920,
			'target'      => $ilove_img_wm_portrait,
			'rotation'    => 0,
		),
		array(
			'label'       => 'IMAGE / portrait (1080×1920) / rot=90°',
			'type'        => 'image',
			'orientation' => 'portrait',
			'img_width'   => 1080,
			'img_height'  => 1920,
			'target'      => $ilove_img_wm_portrait,
			'rotation'    => 90,
		),
		array(
			'label'       => 'TEXT / landscape (1920×1080) / rot=0°',
			'type'        => 'text',
			'orientation' => 'landscape',
			'img_width'   => 1920,
			'img_height'  => 1080,
			'target'      => $ilove_img_wm_landscape,
			'rotation'    => 0,
		),
		array(
			'label'       => 'TEXT / landscape (1920×1080) / rot=90°',
			'type'        => 'text',
			'orientation' => 'landscape',
			'img_width'   => 1920,
			'img_height'  => 1080,
			'target'      => $ilove_img_wm_landscape,
			'rotation'    => 90,
		),
		array(
			'label'       => 'TEXT / portrait (1080×1920) / rot=0°',
			'type'        => 'text',
			'orientation' => 'portrait',
			'img_width'   => 1080,
			'img_height'  => 1920,
			'target'      => $ilove_img_wm_portrait,
			'rotation'    => 0,
		),
		array(
			'label'       => 'TEXT / portrait (1080×1920) / rot=90°',
			'type'        => 'text',
			'orientation' => 'portrait',
			'img_width'   => 1080,
			'img_height'  => 1920,
			'target'      => $ilove_img_wm_portrait,
			'rotation'    => 90,
		),
	);

	foreach ( $ilove_img_wm_matrix as $ilove_img_wm_cell ) {
		ilove_img_wm_verify_out( 'Running cell: ' . $ilove_img_wm_cell['label'] . ' ...' );

		// Warn when rotation cannot be baked (imagerotate unavailable).
		if ( 0 !== $ilove_img_wm_cell['rotation'] && ! $ilove_img_wm_can_rotate ) {
			ilove_img_wm_verify_out( '  WARNING: imagerotate() unavailable — rotation NOT baked; result represents rot=0° instead.' );
		}

		// 1. Create the base GdImage for this cell's overlay type.
		if ( 'image' === $ilove_img_wm_cell['type'] ) {
			// Pure-red 200×100 rectangle — deliberately ≠ 25 % of any target to confirm
			// that style() / the API respects width_percent, not the baked pixel size.
			$ilove_img_wm_base_gd = ilove_img_wm_verify_make_red_gd( 200, 100 );
		} else {
			// TEXT: render_text() with pure-red colour; target_width=0 (style() will scale it).
			$ilove_img_wm_base_gd = $ilove_img_wm_overlay_obj->render_text(
				array(
					'iloveimg_field_text'       => 'WATERMARK',
					'iloveimg_field_text_color' => '#ff0000',
				),
				0
			);
		}

		// 2. Bake rotation through the production style() path:
		// target_width = round( image_width × 25 / 100 ), rotation = cell rotation, opacity = 100.
		$ilove_img_wm_bake_width = (int) round( $ilove_img_wm_cell['img_width'] * 25 / 100 );
		$ilove_img_wm_styled_gd  = $ilove_img_wm_overlay_obj->style(
			$ilove_img_wm_base_gd,
			$ilove_img_wm_bake_width,
			$ilove_img_wm_cell['rotation'],
			100
		);

		// 3. Save to temp PNG; register for cleanup.
		$ilove_img_wm_overlay_path = $ilove_img_wm_overlay_obj->save_png( $ilove_img_wm_styled_gd ); // Destroys $ilove_img_wm_styled_gd.
		$ilove_img_wm_temp_files[] = $ilove_img_wm_overlay_path;

		// Compute the baked overlay's bounding-box dimensions for width_percent compensation.
		// getimagesize() reads the saved PNG without loading a full GD resource.
		$ilove_img_wm_bbox   = getimagesize( $ilove_img_wm_overlay_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.getimagesize_getimagesize -- no WP equivalent; reading a local temp file created by this probe.
		$ilove_img_wm_bbox_w = ( false !== $ilove_img_wm_bbox ) ? (int) $ilove_img_wm_bbox[0] : 1;
		$ilove_img_wm_bbox_h = ( false !== $ilove_img_wm_bbox ) ? (int) $ilove_img_wm_bbox[1] : 1;

		// PRE mode: send raw width_percent=25 (reproduces / characterises Defect 1).
		// POST mode: compensate for the baked overlay's aspect ratio — mirrors Process::style_overlay().
		if ( 'post' === $ilove_img_wm_mode ) {
			$ilove_img_wm_wp_sent = max( 1, (int) round( 25 * $ilove_img_wm_bbox_w / max( $ilove_img_wm_bbox_w, $ilove_img_wm_bbox_h ) ) );
			ilove_img_wm_verify_out( '  width_percent sent: ' . $ilove_img_wm_wp_sent . ' (compensated, bbox=' . $ilove_img_wm_bbox_w . 'x' . $ilove_img_wm_bbox_h . ')' );
		} else {
			$ilove_img_wm_wp_sent = 25;
			ilove_img_wm_verify_out( '  width_percent sent: 25 (raw, bbox=' . $ilove_img_wm_bbox_w . 'x' . $ilove_img_wm_bbox_h . ')' );
		}

		// 4. Run one API watermark task with the baked overlay (rotation=0 sent to API — already baked).
		$ilove_img_wm_cell_result = ilove_img_wm_verify_wm_cell(
			$ilove_img_wm_public_key,
			$ilove_img_wm_secret_key,
			$ilove_img_wm_cell['target'],
			$ilove_img_wm_overlay_path,
			$ilove_img_wm_wp_sent
		);

		$ilove_img_wm_cell['result'] = $ilove_img_wm_cell_result;
		$ilove_img_wm_cells[]        = $ilove_img_wm_cell;

		if ( null !== $ilove_img_wm_cell_result['error'] ) {
			ilove_img_wm_verify_out( '  Error: ' . $ilove_img_wm_cell_result['error'] );
		} else {
			$ilove_img_wm_r          = $ilove_img_wm_cell_result;
			$ilove_img_wm_w_pct      = ( $ilove_img_wm_r['output_width'] > 0 )
				? (float) $ilove_img_wm_r['red_w'] / (float) $ilove_img_wm_r['output_width'] * 100.0
				: 0.0;
			$ilove_img_wm_h_pct      = ( $ilove_img_wm_r['output_height'] > 0 )
				? (float) $ilove_img_wm_r['red_h'] / (float) $ilove_img_wm_r['output_height'] * 100.0
				: 0.0;
			$ilove_img_wm_w_pct_of_w = $ilove_img_wm_w_pct; // red_w as % of output width.
			$ilove_img_wm_h_pct_of_w = ( $ilove_img_wm_r['output_width'] > 0 )
				? (float) $ilove_img_wm_r['red_h'] / (float) $ilove_img_wm_r['output_width'] * 100.0
				: 0.0;
			$ilove_img_wm_long_pct   = ( $ilove_img_wm_r['output_width'] > 0 )
				? (float) max( $ilove_img_wm_r['red_w'], $ilove_img_wm_r['red_h'] ) / (float) $ilove_img_wm_r['output_width'] * 100.0
				: 0.0;

			ilove_img_wm_verify_out(
				sprintf(
					'  red_w=%d px (%.1f %% of img_w, %.1f %% of img_h)  red_h=%d px (%.1f %% of img_w, %.1f %% of img_h)  long_edge=%.1f %% of img_w  output=%dx%d',
					$ilove_img_wm_r['red_w'],
					$ilove_img_wm_w_pct_of_w,
					$ilove_img_wm_w_pct,
					$ilove_img_wm_r['red_h'],
					$ilove_img_wm_h_pct_of_w,
					$ilove_img_wm_h_pct,
					$ilove_img_wm_long_pct,
					$ilove_img_wm_r['output_width'],
					$ilove_img_wm_r['output_height']
				)
			);
		}
	}
} finally {
	Iloveimg::setClientVersion( $ilove_img_wm_branded );
	foreach ( $ilove_img_wm_temp_files as $ilove_img_wm_tf ) {
		wp_delete_file( $ilove_img_wm_tf );
	}
}

// ---------------------------------------------------------------------------
// Assertions
// ---------------------------------------------------------------------------

$ilove_img_wm_scale     = 25.0; // Expected long-edge-as-%-of-image-width (invariant).
$ilove_img_wm_tolerance = 3.0;  // ±3 percentage points, absorbing anti-aliased resampling edges.
$ilove_img_wm_results   = array();

ilove_img_wm_verify_out( '' );
ilove_img_wm_verify_out(
	sprintf(
		'--- Assertions (mode=%s, invariant: long-edge ≈ %.0f %% of img_w, tolerance=±%.0f pp) ---',
		$ilove_img_wm_mode,
		$ilove_img_wm_scale,
		$ilove_img_wm_tolerance
	)
);

foreach ( $ilove_img_wm_cells as $ilove_img_wm_cell ) {
	$ilove_img_wm_r = $ilove_img_wm_cell['result'];

	if ( null !== $ilove_img_wm_r['error'] ) {
		// A cell that errored is always a failure, regardless of mode.
		ilove_img_wm_verify_out( '[FAIL] ' . $ilove_img_wm_cell['label'] . ': API error — ' . $ilove_img_wm_r['error'] );
		$ilove_img_wm_results[] = false;
		continue;
	}

	// Compute long-edge as % of image width.
	$ilove_img_wm_long_pct = ( $ilove_img_wm_r['output_width'] > 0 )
		? (float) max( $ilove_img_wm_r['red_w'], $ilove_img_wm_r['red_h'] ) / (float) $ilove_img_wm_r['output_width'] * 100.0
		: 0.0;

	// Compute height as % of image width (extra diagnostic for the oversize axis).
	$ilove_img_wm_h_pct_of_w = ( $ilove_img_wm_r['output_width'] > 0 )
		? (float) $ilove_img_wm_r['red_h'] / (float) $ilove_img_wm_r['output_width'] * 100.0
		: 0.0;

	$ilove_img_wm_is_90    = ( 90 === $ilove_img_wm_cell['rotation'] );
	$ilove_img_wm_oversize = $ilove_img_wm_long_pct > ( $ilove_img_wm_scale + $ilove_img_wm_tolerance )
		|| $ilove_img_wm_h_pct_of_w > ( $ilove_img_wm_scale + $ilove_img_wm_tolerance );

	// PRE mode: assert 0° cells; for 90° cells print + flag divergence but do NOT fail.
	// POST mode: assert all cells.
	$ilove_img_wm_should_assert = ( 'post' === $ilove_img_wm_mode ) || ! $ilove_img_wm_is_90;

	if ( $ilove_img_wm_should_assert ) {
		$ilove_img_wm_results[] = ilove_img_wm_verify_check_pct(
			$ilove_img_wm_cell['label'] . ' (long-edge % of img_w)',
			$ilove_img_wm_long_pct,
			$ilove_img_wm_scale,
			$ilove_img_wm_tolerance
		);
	} else {
		// PRE mode, 90° cell: print measured values and flag oversize if present.
		$ilove_img_wm_oversize_tag = $ilove_img_wm_oversize ? ' *** OVERSIZE (Defect 1 visible) ***' : '';
		ilove_img_wm_verify_out(
			sprintf(
				'[INFO] %s: long_edge=%.1f %% of img_w, red_h=%.1f %% of img_w (not asserted in pre mode — characterising the defect)%s',
				$ilove_img_wm_cell['label'],
				$ilove_img_wm_long_pct,
				$ilove_img_wm_h_pct_of_w,
				$ilove_img_wm_oversize_tag
			)
		);
	}
}

// ---------------------------------------------------------------------------
// Rotation-invariant verdict
//
// The invariant: for each (type, orientation) pair, the long-edge % at 90° should equal
// the long-edge % at 0° (both ≈ 25 %).  When scale_to_width() runs before rotate() the
// 90°-baked overlay is narrow+tall; the API scales that narrow width to 25 % of image width
// and the tall height blows up → "se agranda en vertical".
// ---------------------------------------------------------------------------

ilove_img_wm_verify_out( '' );
ilove_img_wm_verify_out( '--- Rotation-invariant verdict ---' );

// Index cells by (type, orientation, rotation) for easy lookup.
$ilove_img_wm_cell_index = array();
foreach ( $ilove_img_wm_cells as $ilove_img_wm_cell ) {
	$ilove_img_wm_key                             = $ilove_img_wm_cell['type'] . '_' . $ilove_img_wm_cell['orientation'] . '_' . $ilove_img_wm_cell['rotation'];
	$ilove_img_wm_cell_index[ $ilove_img_wm_key ] = $ilove_img_wm_cell;
}

/** Returns long_edge % of img_w for a cell, or null if errored. */
$ilove_img_wm_long_pct_of = static function ( string $key ) use ( $ilove_img_wm_cell_index ): ?float {
	if ( ! isset( $ilove_img_wm_cell_index[ $key ] ) ) {
		return null;
	}
	$r = $ilove_img_wm_cell_index[ $key ]['result'];
	if ( null !== $r['error'] || 0 === $r['output_width'] ) {
		return null;
	}
	return (float) max( $r['red_w'], $r['red_h'] ) / (float) $r['output_width'] * 100.0;
};

$ilove_img_wm_near = static function ( ?float $val, float $ref, float $tol ): bool {
	return null !== $val && abs( $val - $ref ) <= $tol;
};

foreach ( array( 'image', 'text' ) as $ilove_img_wm_vtype ) {
	foreach ( array( 'landscape', 'portrait' ) as $ilove_img_wm_vorient ) {
		$ilove_img_wm_p0  = $ilove_img_wm_long_pct_of( $ilove_img_wm_vtype . '_' . $ilove_img_wm_vorient . '_0' );
		$ilove_img_wm_p90 = $ilove_img_wm_long_pct_of( $ilove_img_wm_vtype . '_' . $ilove_img_wm_vorient . '_90' );

		$ilove_img_wm_pair_label = strtoupper( $ilove_img_wm_vtype ) . ' / ' . $ilove_img_wm_vorient;

		if ( null === $ilove_img_wm_p0 || null === $ilove_img_wm_p90 ) {
			ilove_img_wm_verify_out( $ilove_img_wm_pair_label . ': could not determine (cell error above).' );
			continue;
		}

		$ilove_img_wm_both_ok  = $ilove_img_wm_near( $ilove_img_wm_p0, 25.0, 3.0 )
			&& $ilove_img_wm_near( $ilove_img_wm_p90, 25.0, 3.0 );
		$ilove_img_wm_rot_over = ! $ilove_img_wm_near( $ilove_img_wm_p90, 25.0, 3.0 )
			&& $ilove_img_wm_p90 > 28.0;

		if ( $ilove_img_wm_both_ok ) {
			ilove_img_wm_verify_out(
				sprintf(
					'%s: invariant HOLDS — 0°=%.1f %%, 90°=%.1f %% (both ≈25 %%).',
					$ilove_img_wm_pair_label,
					$ilove_img_wm_p0,
					$ilove_img_wm_p90
				)
			);
		} elseif ( $ilove_img_wm_near( $ilove_img_wm_p0, 25.0, 3.0 ) && $ilove_img_wm_rot_over ) {
			ilove_img_wm_verify_out(
				sprintf(
					'%s: DEFECT 1 VISIBLE — 0°=%.1f %% (OK) but 90°=%.1f %% (oversize; "se agranda en vertical").',
					$ilove_img_wm_pair_label,
					$ilove_img_wm_p0,
					$ilove_img_wm_p90
				)
			);
		} else {
			ilove_img_wm_verify_out(
				sprintf(
					'%s: unclear — 0°=%.1f %%, 90°=%.1f %%.',
					$ilove_img_wm_pair_label,
					$ilove_img_wm_p0,
					$ilove_img_wm_p90
				)
			);
		}
	}
}

// ---------------------------------------------------------------------------
// Final result
// ---------------------------------------------------------------------------

ilove_img_wm_verify_out( '' );

if ( in_array( false, $ilove_img_wm_results, true ) ) {
	ilove_img_wm_verify_out( 'FAILED: one or more asserted checks did not pass.', true );
}

ilove_img_wm_verify_out(
	'pre' === $ilove_img_wm_mode
		? 'SUCCESS (pre): 0° baseline passed; 90° measurements recorded above (Defect 1 characterisation).'
		: 'SUCCESS (post): all 8 cells confirmed at ≈25 %% long-edge — Defect 1 rotation invariant holds.'
);
