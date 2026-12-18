<?php
/**
 * Manual probe: finds out WHERE an image shown in wp-admin goes stale after a watermark or a
 * Restore. The image URL never changes (the API result overwrites the same file), so a stale
 * image can come from three places:
 *
 *   Layer 1 (disk)    the file on disk is not what the step should have produced.
 *   Layer 2 (HTTP)    the web server answers with a body (or a 304) that differs from the disk.
 *   Layer 3 (browser) the response headers let the browser reuse its copy without asking the
 *                     server (Cache-Control max-age / Expires). This cannot be observed from
 *                     the CLI; it is reported as a WARNING that explains a stale browser.
 *
 * Since the fix, image URLs carry a version (?iloveimg_v=<mtime>-<size>) so browsers fetch a changed file
 * again. The probe registers the plugin's version filters (they are normally hooked on admin_init,
 * which never fires under WP-CLI) and also checks, per step:
 *
 *   ver      each size's URL from wp_get_attachment_image_src() has an iloveimg_v (<mtime>-<size>), and the
 *            version changed whenever the file's content changed.
 *   srcset   every candidate of wp_get_attachment_image_srcset( id, 'full' ) has iloveimg_v.
 *   fragment after WATERMARK, render_watermark_done_fragment() maps every size to its current
 *            versioned URL and includes the Restore button.
 *
 * Before any watermark/restore/API call it also runs self-checks (no API quota, no file writes) on
 * the attachment under test, counted as FAILs of the version layer:
 *
 *   (a) get_upload_path_from_url() rejects '..', '%2e%2e', NUL, other host, lookalike prefix and the
 *       bare baseurl, and still resolves the URL with ?foo=1#x or the other http/https scheme.
 *   (b) add_version_to_url() keeps other query args and is idempotent (one iloveimg_v).
 *   (c) a URL in uploads whose file does not exist is returned unchanged, without PHP warnings.
 *   (d) a URL outside uploads is returned unchanged.
 *   (e) wp_calculate_image_srcset() with attachment ID 0 returns versioned candidates.
 *   (f) the srcset of every size in the metadata is versioned.
 *
 * Layer 2 fetches the versioned URL. Snapshot keys and the HTTP validators stay keyed by the
 * unversioned URL. The layer 3 WARNING is informational only: a changing URL bypasses a reused copy.
 *
 * Each iteration runs the ticket cases and leaves the attachment clean:
 *   WATERMARK -> RESTORE -> WATERMARK -> RESTORE
 *
 * WATERMARK calls Ilove_Img_Wm_Process::watermark() directly. RESTORE runs the REAL AJAX handler
 * Ilove_Img_Wm_Plugin::ilove_img_restore() (nonce, backup copy, regenerate, metas), with
 * wp_send_json_*() neutralised so it does not end the process.
 *
 * WARNING: uses REAL iLoveIMG API calls (2 watermark tasks per size per iteration, i.e. it
 * consumes account quota). It also overwrites the attachment's files and restores them from the
 * plugin backup, so the "backup" option MUST be enabled (the script aborts otherwise). Use a
 * dedicated test image, not a real library image.
 *
 * Usage, from the WordPress root (e.g. Local's "Open site shell"):
 *
 *     wp eval-file wp-content/plugins/iloveimg-wp-watermark/tests/manual/verify-image-refresh.php <id> [iterations] [timeout] [interval]
 *
 *     id          Attachment ID of the test image (required).
 *     iterations  Number of WATERMARK/RESTORE/WATERMARK/RESTORE rounds, 1-20 (default 3).
 *     timeout     Seconds to poll HTTP for a stale body to catch up, 1-600 (default 30).
 *     interval    Seconds between polls, 1-60 (default 2).
 *
 * HTTP requests disable SSL verification because Local uses self-signed certificates.
 * Nonces, API keys and cookies are never printed.
 *
 * Exits with a non-zero code (WP_CLI::error) if any check FAILs. WARNINGs do not change the exit code.
 *
 * @package Ilove_Img_Wm
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 'Run this file with: wp eval-file <path>' . PHP_EOL );
}

use Ilove_Img_Wm\Ilove_Img_Wm_Backup;
use Ilove_Img_Wm\Ilove_Img_Wm_Plugin;
use Ilove_Img_Wm\Ilove_Img_Wm_Process;
use Ilove_Img_Wm\Ilove_Img_Wm_Resources;

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * Hashes every size of an attachment on disk.
 *
 * @param int $id Attachment ID.
 * @return array<string, array{path: string, url: string, vurl: string, ver: string, sha: string|null}> Keyed by size name.
 *         'url' is the unversioned file URL; 'vurl' is what wp_get_attachment_image_src() returns
 *         (versioned once the filters are registered) and 'ver' its iloveimg_v ('' if none).
 */
function ilove_img_wm_refresh_snapshot( $id ) {
	clearstatcache();

	$full_path = get_attached_file( $id );
	$full_url  = wp_get_attachment_url( $id );
	$meta      = wp_get_attachment_metadata( $id );
	$entries   = array(
		'full' => array(
			'path' => $full_path,
			'url'  => $full_url,
		),
	);

	if ( is_array( $meta ) && ! empty( $meta['sizes'] ) ) {
		foreach ( $meta['sizes'] as $size => $data ) {
			$entries[ $size ] = array(
				'path' => trailingslashit( dirname( $full_path ) ) . $data['file'],
				'url'  => trailingslashit( dirname( $full_url ) ) . $data['file'],
			);
		}
	}

	foreach ( $entries as $size => $entry ) {
		$entries[ $size ]['sha'] = is_file( $entry['path'] ) ? sha1_file( $entry['path'] ) : null;

		$src                      = wp_get_attachment_image_src( $id, $size );
		$entries[ $size ]['vurl'] = ( is_array( $src ) && ! empty( $src[0] ) ) ? $src[0] : $entry['url'];
		$entries[ $size ]['ver']  = ilove_img_wm_refresh_url_version( $entries[ $size ]['vurl'] );
	}

	return $entries;
}

/**
 * Reads the version arg of an image URL.
 *
 * @param string $url Image URL.
 * @return string The iloveimg_v (<mtime>-<size>), or '' when missing or not in that format.
 */
function ilove_img_wm_refresh_url_version( $url ) {
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $vars );
	$version = $vars[ Ilove_Img_Wm_Resources::IMAGE_VERSION_ARG ] ?? '';

	return ( is_string( $version ) && 1 === preg_match( '/^\d+-\d+$/', $version ) ) ? $version : '';
}

/**
 * Returns the option-configured watermark sizes (same source as Process::get_configured_sizes()).
 *
 * @return string[]
 */
function ilove_img_wm_refresh_configured_sizes() {
	$options = json_decode( (string) get_option( 'iloveimg_options_watermark' ), true );

	return ( is_array( $options ) && ! empty( $options['iloveimg_field_sizes'] ) && is_array( $options['iloveimg_field_sizes'] ) )
		? $options['iloveimg_field_sizes']
		: array();
}

/**
 * Whether the attachment currently has a backup registered for Restore.
 *
 * @param int $id Attachment ID.
 * @return bool
 */
function ilove_img_wm_refresh_has_backup( $id ) {
	return null !== Ilove_Img_Wm_Backup::get_backup_path( (int) $id );
}

/**
 * Runs a real watermark task, retrying while the queue lock is held by another process.
 *
 * @param int $id Attachment ID.
 * @return array{ok: bool, msg: string}
 */
function ilove_img_wm_refresh_do_watermark( $id ) {
	$result = array();

	for ( $try = 1; $try <= 5; $try++ ) {
		$result = ( new Ilove_Img_Wm_Process() )->watermark( $id );

		if ( ! is_array( $result ) ) {
			return array(
				'ok'  => false,
				'msg' => 'Unexpected watermark() return value.',
			);
		}
		if ( empty( $result['error'] ) ) {
			return array(
				'ok'  => true,
				'msg' => '',
			);
		}
		if ( false === stripos( (string) ( $result['error_msg'] ?? '' ), 'still being processed' ) ) {
			break;
		}
		sleep( 3 );
	}

	return array(
		'ok'  => false,
		'msg' => (string) ( $result['error_msg'] ?? 'Unknown watermark error.' ),
	);
}

/**
 * Runs the REAL restore AJAX handler and reads its JSON answer.
 *
 * Constructing Ilove_Img_Wm_Plugin is safe: its constructor only registers an admin_init hook,
 * which never fires under WP-CLI. wp_send_json_*() ends with wp_die(); in AJAX mode that goes
 * through the wp_die_ajax_handler filter, which we point to a handler that throws instead.
 *
 * @param int $id Attachment ID.
 * @return array{ok: bool, msg: string}
 */
function ilove_img_wm_refresh_do_restore( $id ) {
	$die_handler = static function () {
		return static function () {
			throw new RuntimeException( 'ilove_img_wm_refresh_wp_die' );
		};
	};

	$_POST['_wpnonce'] = wp_create_nonce(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- CLI probe seeding the request the handler verifies.
	$_POST['id']       = $id;

	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', $die_handler );

	ob_start();
	$error = null;
	try {
		( new Ilove_Img_Wm_Plugin() )->ilove_img_restore();
	} catch ( Throwable $e ) {
		// The handler always ends through wp_send_json_*() -> wp_die(), intercepted above; anything else is a real error.
		$error = ( 'ilove_img_wm_refresh_wp_die' === $e->getMessage() ) ? null : get_class( $e ) . ': ' . $e->getMessage();
	} finally {
		$output = (string) ob_get_clean();
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', $die_handler );
		unset( $_POST['_wpnonce'], $_POST['id'] );
	}

	if ( null !== $error ) {
		return array(
			'ok'  => false,
			'msg' => $error,
		);
	}

	$json = json_decode( $output, true );
	if ( ! is_array( $json ) || ! isset( $json['success'] ) ) {
		return array(
			'ok'  => false,
			'msg' => 'Restore handler returned no parsable JSON.',
		);
	}

	return array(
		'ok'  => (bool) $json['success'],
		'msg' => is_string( $json['data'] ?? null ) ? $json['data'] : '',
	);
}

/**
 * Fetches a URL like a browser would (no cache headers) and extracts what matters.
 *
 * @param string     $url     Image URL.
 * @param array|null $cond    Optional validators: 'etag' and 'lm' from a previous response.
 * @return array{status: int, sha: string, h: array<string, string>, error: string}
 */
function ilove_img_wm_refresh_fetch( $url, $cond = null ) {
	$request = array(
		'sslverify' => false, // Local uses self-signed certificates.
		'timeout'   => 15,
	);

	if ( null !== $cond ) {
		if ( '' !== $cond['etag'] ) {
			$request['headers']['If-None-Match'] = $cond['etag'];
		}
		if ( '' !== $cond['lm'] ) {
			$request['headers']['If-Modified-Since'] = $cond['lm'];
		}
	}

	$response = wp_remote_get( $url, $request ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- probe must see raw server behaviour.
	$out      = array(
		'status' => 0,
		'sha'    => '',
		'h'      => array(),
		'error'  => '',
	);

	if ( is_wp_error( $response ) ) {
		$out['error'] = $response->get_error_message();
		return $out;
	}

	$out['status'] = (int) wp_remote_retrieve_response_code( $response );
	$out['sha']    = sha1( wp_remote_retrieve_body( $response ) );

	$names = array(
		'cache-control' => 'cc',
		'expires'       => 'expires',
		'etag'          => 'etag',
		'last-modified' => 'lm',
		'age'           => 'age',
		'x-cache'       => 'xcache',
	);
	foreach ( $names as $header => $key ) {
		$value            = wp_remote_retrieve_header( $response, $header );
		$out['h'][ $key ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
	}

	return $out;
}

/**
 * Tells why a browser could reuse an image response without asking the server.
 *
 * @param array<string, string> $h Headers as returned by ilove_img_wm_refresh_fetch().
 * @return string 'fresh', 'heuristic', or '' when the browser must revalidate.
 */
function ilove_img_wm_refresh_reuse_reason( $h ) {
	$cc = strtolower( $h['cc'] );

	if ( preg_match( '/no-cache|no-store/', $cc ) ) {
		return '';
	}
	if ( preg_match( '/(?<![-\w])max-age=(\d+)/', $cc, $m ) && (int) $m[1] > 0 ) {
		return 'fresh';
	}
	$expires = '' !== $h['expires'] ? strtotime( $h['expires'] ) : false;
	if ( false !== $expires && $expires > time() ) {
		return 'fresh';
	}
	if ( '' === $cc && '' === $h['expires'] && '' !== $h['lm'] ) {
		return 'heuristic';
	}

	return '';
}

/**
 * One-line summary of the caching headers for the output table.
 *
 * @param array<string, string> $h Headers.
 * @return string
 */
function ilove_img_wm_refresh_cache_summary( $h ) {
	if ( '' !== $h['cc'] ) {
		return $h['cc'];
	}

	$parts = array();
	if ( '' !== $h['expires'] ) {
		$parts[] = 'Exp';
	}
	if ( '' !== $h['etag'] ) {
		$parts[] = 'ETag';
	}
	if ( '' !== $h['lm'] ) {
		$parts[] = 'LM';
	}

	return empty( $parts ) ? 'none' : implode( ' ', $parts );
}

/**
 * Checks one size after a step (disk, HTTP, revalidation) and returns its table row.
 *
 * @param array  $ctx   Context: step, pre (snapshot before), baseline, configured, timeout, interval.
 * @param array  $stats Counters, updated by reference.
 * @param array  $prev  Validators and disk hash of the previous step per URL, updated by reference.
 * @param string $size Size name.
 * @param array  $now  Snapshot entry for this size.
 * @return array<string, string> Table row.
 */
function ilove_img_wm_refresh_check_size( $ctx, &$stats, &$prev, $size, $now ) {
	// Layer 1: disk.
	$pre_sha  = $ctx['pre'][ $size ]['sha'] ?? null;
	$base_sha = $ctx['baseline'][ $size ]['sha'] ?? null;

	if ( null === $now['sha'] ) {
		$disk = 'FAIL missing';
		++$stats['fail'];
		$stats['layers']['disk'] = true;
	} elseif ( 'WATERMARK' === $ctx['step'] && in_array( $size, $ctx['configured'], true ) ) {
		// Compared with the state right before the step (clean, i.e. the baseline for "full").
		if ( $now['sha'] !== $pre_sha ) {
			$disk = 'OK changed';
		} else {
			$disk = 'FAIL same';
			++$stats['fail'];
			$stats['layers']['disk'] = true;
		}
	} elseif ( 'RESTORE' === $ctx['step'] && 'full' === $size ) {
		if ( $now['sha'] === $base_sha ) {
			$disk = 'OK =base';
		} else {
			$disk = 'FAIL !=base';
			++$stats['fail'];
			$stats['layers']['disk'] = true;
		}
	} elseif ( 'RESTORE' === $ctx['step'] ) {
		// Regenerated sub-sizes need not be byte-identical.
		$disk = 'INFO ' . ( $now['sha'] === $base_sha ? '=base' : '!=base' );
	} else {
		$disk = 'INFO ' . ( $now['sha'] === $pre_sha ? 'same' : 'changed' );
	}

	// Version: iloveimg_v (<mtime>-<size>) present, and changed whenever the content changed.
	$pre_ver = $ctx['pre'][ $size ]['ver'] ?? null;
	if ( '' === $now['ver'] ) {
		$ver = 'FAIL none';
		++$stats['fail'];
		$stats['layers']['version'] = true;
	} elseif ( null !== $pre_sha && null !== $pre_ver && $now['sha'] !== $pre_sha && $now['ver'] === $pre_ver ) {
		$ver = 'FAIL unchanged';
		++$stats['fail'];
		$stats['layers']['version'] = true;
	} else {
		$ver = 'OK ' . $now['ver'];
	}

	// Layer 2a: request the versioned URL (what the page shows), poll while the body differs from the disk.
	$resp  = ilove_img_wm_refresh_fetch( $now['vurl'] );
	$delay = '-';
	if ( '' !== $resp['error'] || 200 !== $resp['status'] ) {
		$http = 'FAIL ' . ( '' !== $resp['error'] ? 'ERR ' . $resp['error'] : 'HTTP ' . $resp['status'] );
		++$stats['fail'];
		$stats['layers']['http'] = true;
	} elseif ( $resp['sha'] === $now['sha'] ) {
		$http = 'OK';
	} else {
		$start = microtime( true );
		while ( $resp['sha'] !== $now['sha'] && ( microtime( true ) - $start ) < $ctx['timeout'] ) {
			sleep( $ctx['interval'] );
			$resp = ilove_img_wm_refresh_fetch( $now['vurl'] );
		}
		$http = 'FAIL stale body';
		++$stats['fail'];
		$stats['layers']['http'] = true;
		$delay                   = ( $resp['sha'] === $now['sha'] ) ? sprintf( '%.1fs', microtime( true ) - $start ) : 'never (' . $ctx['timeout'] . 's)';
	}

	// Layer 2b: conditional revalidation with the PREVIOUS step's validators.
	$before = $prev[ $now['url'] ] ?? null;
	if ( null !== $before && ( '' !== $before['etag'] || '' !== $before['lm'] ) ) {
		$cond = ilove_img_wm_refresh_fetch( $now['vurl'], $before );
		if ( 304 === $cond['status'] && $before['disk_sha'] !== $now['sha'] ) {
			$http .= ' + FAIL 304';
			++$stats['fail'];
			$stats['layers']['http'] = true;
		}
	}

	// Layer 3: can a browser reuse this response without revalidating?
	$cache  = ilove_img_wm_refresh_cache_summary( $resp['h'] );
	$reason = ilove_img_wm_refresh_reuse_reason( $resp['h'] );
	if ( '' !== $reason ) {
		$cache .= ' | WARN ' . $reason;
		++$stats['warn'];
		$stats['layers']['browser']  = true;
		$stats['reasons'][ $reason ] = true;
	}

	if ( '' === $resp['error'] ) {
		$prev[ $now['url'] ] = array(
			'etag'     => $resp['h']['etag'],
			'lm'       => $resp['h']['lm'],
			'disk_sha' => $now['sha'],
		);
	}

	return array(
		'it'    => (string) $ctx['it'],
		'step'  => $ctx['label'],
		'size'  => $size,
		'disk'  => $disk,
		'ver'   => $ver,
		'http'  => $http,
		'delay' => $delay,
		'cache' => $cache,
	);
}

/**
 * Checks that every candidate of a srcset string carries iloveimg_v.
 *
 * @param string|false $srcset The srcset string.
 * @param string       $label  Name shown in the result line.
 * @param array        $stats  Counters, updated by reference.
 * @return string Result line.
 */
function ilove_img_wm_refresh_check_srcset( $srcset, $label, &$stats ) {
	if ( ! is_string( $srcset ) || '' === $srcset ) {
		return $label . ': INFO none (single size)';
	}

	$missing = array();
	foreach ( explode( ',', $srcset ) as $candidate ) {
		$parts = preg_split( '/\s+/', trim( $candidate ) );
		if ( '' === ilove_img_wm_refresh_url_version( (string) $parts[0] ) ) {
			$missing[] = (string) $parts[0];
		}
	}
	if ( empty( $missing ) ) {
		return $label . ': OK';
	}

	++$stats['fail'];
	$stats['layers']['version'] = true;

	return $label . ': FAIL no iloveimg_v in ' . implode( ' ', $missing );
}

/**
 * Self-checks of the URL helpers on the attachment under test. Does not call the API or write files.
 *
 * @param int   $id    Attachment ID.
 * @param array $stats Counters, updated by reference.
 * @return void
 */
function ilove_img_wm_refresh_self_checks( $id, &$stats ) {
	$uploads = wp_get_upload_dir();
	$base    = untrailingslashit( $uploads['baseurl'] );
	$url     = (string) strtok( (string) wp_get_attachment_url( $id ), '?#' );
	$path    = get_attached_file( $id );
	$report  = static function ( $name, $ok, $detail = '' ) use ( &$stats ) {
		if ( ! $ok ) {
			++$stats['fail'];
			$stats['layers']['version'] = true;
		}
		WP_CLI::log( 'self-check ' . $name . ': ' . ( $ok ? 'OK' : 'FAIL' ) . ( ( ! $ok && '' !== $detail ) ? ' ' . $detail : '' ) );
	};

	// (a) Path mapping: unsafe URLs rejected, safe ones resolved.
	$rejected = array(
		'dotdot'         => $base . '/../wp-config.php',
		'encoded dotdot' => $base . '/%2e%2e/wp-config.php',
		'NUL byte'       => $base . '/a%00.jpg',
		'other host'     => 'https://other.invalid/' . ltrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ),
		'lookalike'      => $base . '-evil/a.jpg',
		'bare baseurl'   => $base,
	);
	foreach ( $rejected as $name => $bad_url ) {
		$got = Ilove_Img_Wm_Resources::get_upload_path_from_url( $bad_url );
		$report( 'path rejects ' . $name, '' === $got, 'returned a path' );
	}

	$other_scheme = ( 0 === strpos( $url, 'https:' ) ) ? 'http:' . substr( $url, 6 ) : 'https:' . substr( $url, 5 );
	$accepted     = array(
		'query and fragment' => $url . '?foo=1#x',
		'other scheme'       => $other_scheme,
	);
	foreach ( $accepted as $name => $good_url ) {
		$report( 'path resolves ' . $name, Ilove_Img_Wm_Resources::get_upload_path_from_url( $good_url ) === $path, 'did not map to the attached file' );
	}

	// (b) add_version_to_url(): keeps other args, idempotent.
	$once  = Ilove_Img_Wm_Resources::add_version_to_url( $url . '?foo=1' );
	$twice = Ilove_Img_Wm_Resources::add_version_to_url( $once );
	parse_str( (string) wp_parse_url( $once, PHP_URL_QUERY ), $vars );
	$report( 'add_version keeps other args', isset( $vars['foo'] ) && '1' === $vars['foo'] && '' !== ilove_img_wm_refresh_url_version( $once ), 'foo=1 or iloveimg_v missing' );
	$report( 'add_version is idempotent', $once === $twice && 1 === substr_count( $twice, Ilove_Img_Wm_Resources::IMAGE_VERSION_ARG . '=' ), 'second call changed the URL or repeated iloveimg_v' );

	// (c) Missing file in uploads: unchanged, no PHP warning.
	$missing_url = $base . '/iloveimg-self-check-missing-file.jpg';
	$warnings    = array();
	set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DevelopmentFunctions -- probe captures warnings.
		static function ( $errno, $errstr ) use ( &$warnings ) {
			$warnings[] = $errno . ': ' . $errstr;
			return true;
		}
	);
	$missing_result = Ilove_Img_Wm_Resources::add_version_to_url( $missing_url );
	restore_error_handler();
	$report( 'missing file unchanged', $missing_result === $missing_url, 'URL was modified' );
	$report( 'missing file raises no warning', empty( $warnings ), 'PHP raised ' . count( $warnings ) . ' warning(s)' );

	// (d) Outside uploads.
	$outside = includes_url( 'images/media/default.png' );
	$report( 'outside uploads unchanged', Ilove_Img_Wm_Resources::add_version_to_url( $outside ) === $outside, 'URL was modified' );

	// (e) srcset calculated without an attachment ID (as some admin screens do).
	$meta = wp_get_attachment_metadata( $id );
	if ( is_array( $meta ) && ! empty( $meta['width'] ) && ! empty( $meta['height'] ) ) {
		$srcset = wp_calculate_image_srcset( array( (int) $meta['width'], (int) $meta['height'] ), $url, $meta, 0 );
		WP_CLI::log( ilove_img_wm_refresh_check_srcset( $srcset, 'self-check srcset without attachment ID', $stats ) );
	} else {
		WP_CLI::log( 'self-check srcset without attachment ID: INFO no image metadata' );
	}
}

/**
 * Step-level checks: srcset versioning and, after WATERMARK, the done fragment.
 *
 * @param string $step  'WATERMARK' or 'RESTORE'.
 * @param int    $id    Attachment ID.
 * @param array  $now   Snapshot after the step.
 * @param array  $stats Counters, updated by reference.
 * @return string[] Result lines.
 */
function ilove_img_wm_refresh_check_step( $step, $id, $now, &$stats ) {
	$lines = array();

	// srcset: every candidate of every size carries the version.
	$meta  = wp_get_attachment_metadata( $id );
	$sizes = array( 'full' );
	if ( is_array( $meta ) && ! empty( $meta['sizes'] ) ) {
		$sizes = array_merge( $sizes, array_keys( $meta['sizes'] ) );
	}
	foreach ( $sizes as $size ) {
		$lines[] = ilove_img_wm_refresh_check_srcset( wp_get_attachment_image_srcset( $id, $size ), 'srcset ' . $size, $stats );
	}

	if ( 'WATERMARK' !== $step ) {
		return $lines;
	}

	// Done fragment returned to the page: URL map and Restore button.
	ob_start();
	Ilove_Img_Wm_Resources::render_watermark_done_fragment( $id );
	$html = (string) ob_get_clean();

	$expected = array();
	foreach ( $now as $entry ) {
		$expected[ (string) strtok( $entry['vurl'], '?#' ) ] = $entry['vurl'];
	}
	$actual = null;
	if ( preg_match( '/data-iloveimg-wm-image-urls="([^"]*)"/', $html, $m ) ) {
		$actual = json_decode( wp_specialchars_decode( $m[1], ENT_QUOTES ), true );
	}
	ksort( $expected );
	if ( is_array( $actual ) ) {
		ksort( $actual );
	}

	if ( $actual === $expected ) {
		$lines[] = 'fragment urls: OK';
	} else {
		$lines[] = 'fragment urls: FAIL map ' . ( is_array( $actual ) ? 'differs from the current versioned URLs' : 'missing or not JSON' );
		++$stats['fail'];
		$stats['layers']['version'] = true;
	}

	// The precondition guarantees the backup option is on, so the Restore button must be there.
	if ( false !== strpos( $html, 'iloveimg_restore_button' ) ) {
		$lines[] = 'fragment restore button: OK';
	} else {
		$lines[] = 'fragment restore button: FAIL missing';
		++$stats['fail'];
		$stats['layers']['version'] = true;
	}

	return $lines;
}

// ---------------------------------------------------------------------------
// Arguments
// ---------------------------------------------------------------------------

$ilove_img_wm_args = ( isset( $args ) && is_array( $args ) ) ? $args : array();

if ( ! isset( $ilove_img_wm_args[0] ) || ! ctype_digit( (string) $ilove_img_wm_args[0] ) || (int) $ilove_img_wm_args[0] < 1 ) {
	WP_CLI::error( 'Usage: wp eval-file <this file> <attachment_id> [iterations] [timeout] [interval]. The attachment ID is required and must be a positive integer.' );
}

$ilove_img_wm_id       = (int) $ilove_img_wm_args[0];
$ilove_img_wm_settings = array(
	'iterations' => 3,
	'timeout'    => 30,
	'interval'   => 2,
);

foreach ( array(
	1 => array( 'iterations', 1, 20 ),
	2 => array( 'timeout', 1, 600 ),
	3 => array( 'interval', 1, 60 ),
) as $ilove_img_wm_pos => $ilove_img_wm_def ) {
	if ( ! isset( $ilove_img_wm_args[ $ilove_img_wm_pos ] ) ) {
		continue;
	}
	$ilove_img_wm_raw = (string) $ilove_img_wm_args[ $ilove_img_wm_pos ];
	if ( ! ctype_digit( $ilove_img_wm_raw ) || (int) $ilove_img_wm_raw < $ilove_img_wm_def[1] || (int) $ilove_img_wm_raw > $ilove_img_wm_def[2] ) {
		WP_CLI::error( sprintf( 'Invalid %1$s "%2$s": expected an integer between %3$d and %4$d.', $ilove_img_wm_def[0], $ilove_img_wm_raw, $ilove_img_wm_def[1], $ilove_img_wm_def[2] ) );
	}
	$ilove_img_wm_settings[ $ilove_img_wm_def[0] ] = (int) $ilove_img_wm_raw;
}

$ilove_img_wm_iterations = $ilove_img_wm_settings['iterations'];
$ilove_img_wm_timeout    = $ilove_img_wm_settings['timeout'];
$ilove_img_wm_interval   = $ilove_img_wm_settings['interval'];

// ---------------------------------------------------------------------------
// Preconditions
// ---------------------------------------------------------------------------

if ( 'attachment' !== get_post_type( $ilove_img_wm_id ) || ! in_array( get_post_mime_type( $ilove_img_wm_id ), Ilove_Img_Wm_Plugin::$accepted_file_format, true ) ) {
	WP_CLI::error( sprintf( 'Attachment %d does not exist or is not an accepted image (%s).', $ilove_img_wm_id, implode( ', ', Ilove_Img_Wm_Plugin::$accepted_file_format ) ) );
}

$ilove_img_wm_opts_wm       = json_decode( (string) get_option( 'iloveimg_options_watermark' ), true );
$ilove_img_wm_opts_compress = json_decode( (string) get_option( 'iloveimg_options_compress' ), true );

if ( ! isset( $ilove_img_wm_opts_compress['iloveimg_field_backup'] ) && ! isset( $ilove_img_wm_opts_wm['iloveimg_field_backup'] ) ) {
	WP_CLI::error( 'The backup option is disabled, so Restore is impossible. Enable "backup" in the plugin settings and run again.' );
}

$ilove_img_wm_configured = ilove_img_wm_refresh_configured_sizes();
if ( empty( $ilove_img_wm_configured ) || ! isset( $ilove_img_wm_opts_wm['iloveimg_field_type'] ) ) {
	WP_CLI::error( 'No watermark is configured. Set up the watermark (type and sizes) in the plugin settings first.' );
}

// The restore nonce and capabilities depend on the current user.
if ( ! current_user_can( 'manage_options' ) ) {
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

// Normally hooked on admin_init, which never fires under WP-CLI. Not the whole admin_init(): it would
// also hook process_attachment and could auto-watermark during the Restore regeneration.
( new Ilove_Img_Wm_Plugin() )->register_image_version_filters();

WP_CLI::log( sprintf( 'Image refresh probe: attachment %d, %d iteration(s), poll timeout %ds every %ds, user %d.', $ilove_img_wm_id, $ilove_img_wm_iterations, $ilove_img_wm_timeout, $ilove_img_wm_interval, get_current_user_id() ) );
WP_CLI::log( 'Watermarked sizes: ' . implode( ', ', $ilove_img_wm_configured ) );

$ilove_img_wm_stats = array(
	'fail'       => 0,
	'warn'       => 0,
	'steps'      => 0,
	'layers'     => array(),
	'reasons'    => array(),
	'step_error' => '',
);

ilove_img_wm_refresh_self_checks( $ilove_img_wm_id, $ilove_img_wm_stats );

if ( ilove_img_wm_refresh_has_backup( $ilove_img_wm_id ) ) {
	WP_CLI::log( 'Attachment already has a backup: restoring it first for a clean baseline.' );
	$ilove_img_wm_res = ilove_img_wm_refresh_do_restore( $ilove_img_wm_id );
	if ( ! $ilove_img_wm_res['ok'] ) {
		WP_CLI::error( 'Could not restore the attachment before starting: ' . $ilove_img_wm_res['msg'] );
	}
}

// ---------------------------------------------------------------------------
// Baseline
// ---------------------------------------------------------------------------

$ilove_img_wm_baseline = ilove_img_wm_refresh_snapshot( $ilove_img_wm_id );
$ilove_img_wm_prev     = array();

foreach ( $ilove_img_wm_baseline as $ilove_img_wm_size => $ilove_img_wm_entry ) {
	if ( null === $ilove_img_wm_entry['sha'] ) {
		WP_CLI::error( sprintf( 'Baseline file for size "%s" is missing on disk: %s', $ilove_img_wm_size, $ilove_img_wm_entry['path'] ) );
	}
	// Seeds the validators used by the first revalidation check.
	$ilove_img_wm_seed = ilove_img_wm_refresh_fetch( $ilove_img_wm_entry['url'] );
	if ( '' === $ilove_img_wm_seed['error'] ) {
		$ilove_img_wm_prev[ $ilove_img_wm_entry['url'] ] = array(
			'etag'     => $ilove_img_wm_seed['h']['etag'],
			'lm'       => $ilove_img_wm_seed['h']['lm'],
			'disk_sha' => $ilove_img_wm_entry['sha'],
		);
	}
	WP_CLI::log( sprintf( 'Baseline %-14s %s  %s', $ilove_img_wm_size, substr( (string) $ilove_img_wm_entry['sha'], 0, 10 ), $ilove_img_wm_entry['url'] ) );
}

// ---------------------------------------------------------------------------
// Iterations
// ---------------------------------------------------------------------------

$ilove_img_wm_sequence = array(
	array( 'WATERMARK', 1 ),
	array( 'RESTORE', 1 ),
	array( 'WATERMARK', 2 ),
	array( 'RESTORE', 2 ),
);
$ilove_img_wm_aborted  = false;

for ( $ilove_img_wm_it = 1; $ilove_img_wm_it <= $ilove_img_wm_iterations && ! $ilove_img_wm_aborted; $ilove_img_wm_it++ ) {
	foreach ( $ilove_img_wm_sequence as $ilove_img_wm_seq ) {
		list( $ilove_img_wm_step, $ilove_img_wm_nth ) = $ilove_img_wm_seq;
		$ilove_img_wm_label                           = $ilove_img_wm_step . ' #' . $ilove_img_wm_nth;
		$ilove_img_wm_pre                             = ilove_img_wm_refresh_snapshot( $ilove_img_wm_id );

		$ilove_img_wm_res = ( 'WATERMARK' === $ilove_img_wm_step )
			? ilove_img_wm_refresh_do_watermark( $ilove_img_wm_id )
			: ilove_img_wm_refresh_do_restore( $ilove_img_wm_id );

		WP_CLI::log( '' );
		WP_CLI::log( sprintf( '== Iteration %d/%d: %s ==', $ilove_img_wm_it, $ilove_img_wm_iterations, $ilove_img_wm_label ) );

		if ( ! $ilove_img_wm_res['ok'] ) {
			WP_CLI::warning( sprintf( 'FAIL step %s: %s', $ilove_img_wm_label, $ilove_img_wm_res['msg'] ) );
			++$ilove_img_wm_stats['fail'];
			$ilove_img_wm_stats['step_error'] = sprintf( 'step %s (iteration %d) failed: %s', $ilove_img_wm_label, $ilove_img_wm_it, $ilove_img_wm_res['msg'] );
			$ilove_img_wm_aborted             = true; // Later steps would depend on this one.
			break;
		}

		++$ilove_img_wm_stats['steps'];

		// Sizes may change after the regeneration done by Restore: re-read them.
		$ilove_img_wm_now = ilove_img_wm_refresh_snapshot( $ilove_img_wm_id );
		$ilove_img_wm_ctx = array(
			'it'         => $ilove_img_wm_it,
			'step'       => $ilove_img_wm_step,
			'label'      => $ilove_img_wm_label,
			'pre'        => $ilove_img_wm_pre,
			'baseline'   => $ilove_img_wm_baseline,
			'configured' => ilove_img_wm_refresh_configured_sizes(),
			'timeout'    => $ilove_img_wm_timeout,
			'interval'   => $ilove_img_wm_interval,
		);

		$ilove_img_wm_rows = array();
		foreach ( $ilove_img_wm_now as $ilove_img_wm_size => $ilove_img_wm_entry ) {
			$ilove_img_wm_rows[] = ilove_img_wm_refresh_check_size( $ilove_img_wm_ctx, $ilove_img_wm_stats, $ilove_img_wm_prev, $ilove_img_wm_size, $ilove_img_wm_entry );
		}

		WP_CLI\Utils\format_items( 'table', $ilove_img_wm_rows, array( 'it', 'step', 'size', 'disk', 'ver', 'http', 'delay', 'cache' ) );

		foreach ( ilove_img_wm_refresh_check_step( $ilove_img_wm_step, $ilove_img_wm_id, $ilove_img_wm_now, $ilove_img_wm_stats ) as $ilove_img_wm_line ) {
			WP_CLI::log( $ilove_img_wm_line );
		}

		// The backup (post meta iloveimg_backup) must hold the original: its sha1 equals the clean baseline.
		if ( 'WATERMARK' === $ilove_img_wm_step ) {
			$ilove_img_wm_backup_path = Ilove_Img_Wm_Backup::get_backup_path( $ilove_img_wm_id );
			if ( null !== $ilove_img_wm_backup_path && sha1_file( $ilove_img_wm_backup_path ) === $ilove_img_wm_baseline['full']['sha'] ) {
				WP_CLI::log( 'backup sha1 = original: OK' );
			} else {
				WP_CLI::log( 'backup sha1 = original: FAIL backup missing or differs from the original' );
				++$ilove_img_wm_stats['fail'];
				$ilove_img_wm_stats['layers']['disk'] = true;
			}
		}
	}
}

// ---------------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------------

WP_CLI::log( '' );
WP_CLI::log( sprintf( '== Summary: %d step(s) run, %d FAIL, %d WARNING ==', $ilove_img_wm_stats['steps'], $ilove_img_wm_stats['fail'], $ilove_img_wm_stats['warn'] ) );

$ilove_img_wm_labels = array(
	'disk'    => 'layer 1 (disk) not updated as expected',
	'http'    => 'layer 2 (HTTP/server) served stale content or a wrong 304',
	'version' => 'image URL version (iloveimg_v) missing, not updated, or not in the srcset/done fragment',
);
$ilove_img_wm_found  = array();
foreach ( $ilove_img_wm_labels as $ilove_img_wm_key => $ilove_img_wm_label ) {
	if ( ! empty( $ilove_img_wm_stats['layers'][ $ilove_img_wm_key ] ) ) {
		$ilove_img_wm_found[] = $ilove_img_wm_label;
	}
}

$ilove_img_wm_legend = array(
	'heuristic' => 'heuristic = no Cache-Control/Expires, only Last-Modified: browsers may cache by heuristic and skip revalidation (irrelevant for versioned URLs: a changed file gets a new URL).',
	'fresh'     => 'fresh = Cache-Control max-age (>0) or a future Expires: browsers may reuse their copy without asking the server (irrelevant for versioned URLs: a changed file gets a new URL).',
);
foreach ( array_keys( $ilove_img_wm_stats['reasons'] ) as $ilove_img_wm_reason ) {
	WP_CLI::log( 'WARN ' . $ilove_img_wm_legend[ $ilove_img_wm_reason ] );
}

if ( '' !== $ilove_img_wm_stats['step_error'] ) {
	$ilove_img_wm_verdict = 'Verdict: probe could not complete: ' . $ilove_img_wm_stats['step_error'];
	if ( ! empty( $ilove_img_wm_found ) ) {
		$ilove_img_wm_verdict .= ' Staleness found before that in: ' . implode( '; ', $ilove_img_wm_found ) . '.';
	}
} elseif ( ! empty( $ilove_img_wm_found ) ) {
	$ilove_img_wm_verdict = 'Verdict: staleness found in: ' . implode( '; ', $ilove_img_wm_found ) . '.';
} elseif ( $ilove_img_wm_stats['warn'] > 0 ) {
	$ilove_img_wm_verdict = sprintf( 'Verdict: disk and HTTP fresh in all %d steps and every image URL is versioned; the heuristic-cache WARNs (%s) do not apply because image URLs change with each file change.', $ilove_img_wm_stats['steps'], implode( ', ', array_keys( $ilove_img_wm_stats['reasons'] ) ) );
} else {
	$ilove_img_wm_verdict = 'Verdict: disk and HTTP were fresh and headers force revalidation; no staleness detected.';
}

if ( $ilove_img_wm_stats['fail'] > 0 ) {
	WP_CLI::error( $ilove_img_wm_verdict );
}

WP_CLI::success( $ilove_img_wm_verdict );
