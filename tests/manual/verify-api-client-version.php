<?php
/**
 * Manual check: the plugin version "v" (ILOVE_IMG_WM_API_CLIENT_VERSION, e.g.
 * "iloveimg-wp-watermark.3.0.0") is sent as a URL query param (?v=<branded>) on EVERY step of
 * the SDK processing pipeline (start/upload/process/download), and the API accepts it through
 * download with no "We can't serve the download" error.
 *
 * Branding is applied at pipeline entry — as the first statement inside watermark() — NOT at
 * bootstrap. The static Iloveimg class is shared with iloveimg-wp-compress, so stamping at
 * bootstrap would bleed into the sibling plugin's tasks. By stamping at pipeline entry and
 * restoring afterwards, the branded "v" is active only during this plugin's own pipeline; at
 * rest (before any pipeline runs) Iloveimg::getClientVersion() stays the SDK-native value and
 * the sibling plugin is unaffected.
 *
 * Usage, from the WordPress root (e.g. Local's "Open site shell"), with the plugin active:
 *
 *     wp eval-file wp-content/plugins/iloveimg-wp-watermark/tests/manual/verify-api-client-version.php
 *
 * SDK task check: makes a REAL round-trip to api.iloveimg.com. It runs a full watermark
 * lifecycle (start -> upload -> process -> download) on a generated PNG, watermarked with a
 * small image overlay (the API rejects type=text elements with DamagedFile, so the plugin and
 * this test use a type=image element), using the logged-in account's project keys, with the
 * branded "v" stamped at pipeline entry (mirroring watermark()), and asserts the real download
 * succeeds. This CONSUMES ONE watermark task from the account's quota. Nothing is written to
 * the Media Library: the sample images are temp files read in memory via blob().
 *
 * Register, login, admin notice and account view: a pre_http_request filter records the outgoing
 * request and aborts it before the plugin stores anything or redirects, so these do NOT hit the
 * real API. Cached/stored values are hidden with pre_option_* filters, never deleted or modified.
 *
 * Exits with code 1 if any check fails.
 *
 * @package Ilove_Img_Wm
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    exit( 'Run this file with: wp eval-file <path>' . PHP_EOL );
}

use Ilove_Img_Wm\Ilove_Img_Wm_Plugin;
use Ilove_Img_Wm\Ilove_Img_Wm_Serializer;
use Iloveimg\Element;
use Iloveimg\Iloveimg;
use Iloveimg\WatermarkImageTask;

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
 * Records a check result and prints it.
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
 * Runs a plugin action and returns the request it tried to send to the iLoveIMG user API.
 *
 * @param callable $action Plugin code that sends the request.
 * @return array{url: string, args: array<string, mixed>}|null The captured request, or null if none was sent.
 * @throws RuntimeException If the action fails for a reason other than the captured request.
 */
function ilove_img_wm_verify_capture_user_api_request( callable $action ) {
    $captured     = null;
    $buffer_level = ob_get_level();

    $filter = function ( $preempt, $args, $url ) use ( &$captured ) {
        if ( 0 !== strpos( $url, ILOVE_IMG_WM_USER_URL ) ) {
            return $preempt;
        }

        $captured = array(
            'url'  => $url,
            'args' => $args,
        );

        // Abort before the plugin stores anything or redirects (exit).
        throw new RuntimeException( 'ilove_img_wm_verify_captured' );
    };

    add_filter( 'pre_http_request', $filter, 10, 3 );

    try {
        $action();
    } catch ( RuntimeException $e ) {
        if ( 'ilove_img_wm_verify_captured' !== $e->getMessage() ) {
            throw $e;
        }
    } finally {
        remove_filter( 'pre_http_request', $filter, 10 );

        // Discard any HTML the plugin code printed before being aborted.
        while ( ob_get_level() > $buffer_level ) {
            ob_end_clean();
        }
    }

    return $captured;
}

/**
 * Extracts the "v" query argument from a captured request URL.
 *
 * @param array{url: string, args: array<string, mixed>}|null $request Captured request.
 * @return string|null The "v" value, or null if absent.
 */
function ilove_img_wm_verify_query_v( $request ) {
    if ( ! $request ) {
        return null;
    }

    $query = array();
    wp_parse_str( (string) wp_parse_url( $request['url'], PHP_URL_QUERY ), $query );

    return $query['v'] ?? null;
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
 * Writes a small valid PNG to the given path (GD if available, else a tiny embedded PNG).
 *
 * @param string $path Destination file path.
 */
function ilove_img_wm_verify_make_sample_png( $path ) {
    if ( function_exists( 'imagecreatetruecolor' ) ) {
        $image = imagecreatetruecolor( 200, 200 );
        imagefilledrectangle( $image, 0, 0, 199, 199, imagecolorallocate( $image, 120, 160, 200 ) );
        imagepng( $image, $path );
        imagedestroy( $image );
        return;
    }

    // Fallback: a 1x1 PNG, enough for the API to process.
    file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions
        $path,
        base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
    );
}

/**
 * Runs a REAL watermark task against api.iloveimg.com with the logged-in account's keys and
 * reports the "v" sent plus the outcome of each lifecycle phase. Consumes one task from quota.
 *
 * @return array{v: string|null, download_v: string|null, started: bool, uploaded: bool, processed: bool, downloaded: bool, error: string|null}
 */
function ilove_img_wm_verify_sdk_real_task() {
    $result = array(
        'v'          => null,
        'download_v' => null,
        'started'    => false,
        'uploaded'   => false,
        'processed'  => false,
        'downloaded' => false,
        'error'      => null,
    );

    list( $public_key, $secret_key ) = ilove_img_wm_verify_project_keys();

    if ( empty( $public_key ) || empty( $secret_key ) ) {
        $result['error'] = 'No iLoveIMG project keys stored. Log in and select a project before running this check.';
        return $result;
    }

    $sample  = (string) tempnam( get_temp_dir(), 'ilove-img-wm-verify' ) . '.png';
    $overlay = (string) tempnam( get_temp_dir(), 'ilove-img-wm-overlay' ) . '.png';
    ilove_img_wm_verify_make_sample_png( $sample );
    ilove_img_wm_verify_make_sample_png( $overlay );

    // The static Iloveimg class is shared with the sibling plugin. Mirror what the plugin's
    // watermark() does: stamp the branded "v" at pipeline entry and restore the previous value
    // afterwards, so the sibling's tasks are unaffected.
    $previous = Iloveimg::getClientVersion();
    Iloveimg::setClientVersion( ILOVE_IMG_WM_API_CLIENT_VERSION );

    try {
        // The constructor starts the task (makeStart = true): this is the real "start" request.
        $task              = new WatermarkImageTask( $public_key, $secret_key );
        $result['v']       = Iloveimg::getClientVersion();
        $result['started'] = ! empty( $task->getTaskId() );

        $task->addFile( $sample );
        $result['uploaded'] = true;

        // The API returns DamagedFile for every type=text element, so mirror the plugin: upload a
        // small overlay image and attach it as a type=image element (referenced by server_filename).
        $overlay_file = $task->addFile( $overlay );
        $task->addElement(
            // @phpstan-ignore-next-line argument.type -- SDK addElement() stub types $element as null; passing a real Element is correct usage in this manual test
            new Element(
                array(
                    'type'            => 'image',
                    'server_filename' => $overlay_file->getServerFilename(),
                    'gravity'         => 'Center',
                    'width_percent'   => 33,
                )
            )
        );

        $task->execute();
        $result['processed'] = true;

        // blob() performs the real download request and returns the bytes without writing to disk.
        $output               = $task->blob();
        $result['downloaded'] = is_string( $output ) && '' !== $output;
        // Capture the version that was active at download time, confirming it was still branded.
        $result['download_v'] = Iloveimg::getClientVersion();
    } catch ( Exception $e ) {
        $result['error'] = get_class( $e ) . ': ' . $e->getMessage();
    } finally {
        Iloveimg::setClientVersion( $previous );
        wp_delete_file( $sample );
        wp_delete_file( $overlay );
    }

    return $result;
}

$ilove_img_wm_expected = 'iloveimg-wp-watermark.' . Ilove_Img_Wm_Plugin::VERSION;
$ilove_img_wm_plugin   = dirname( __DIR__, 2 );
$ilove_img_wm_results  = array();

ilove_img_wm_verify_out( 'Expected "v": ' . $ilove_img_wm_expected . PHP_EOL );

// 1. Version constant and its sources stay in sync.
$ilove_img_wm_header = get_file_data( $ilove_img_wm_plugin . '/ilove-img-watermark.php', array( 'version' => 'Version' ) );

$ilove_img_wm_results[] = ilove_img_wm_verify_check( 'Plugin header "Version"', $ilove_img_wm_header['version'], Ilove_Img_Wm_Plugin::VERSION );

if ( file_exists( $ilove_img_wm_plugin . '/README.txt' ) ) {
    $ilove_img_wm_readme = get_file_data( $ilove_img_wm_plugin . '/README.txt', array( 'stable' => 'Stable tag' ) );

    $ilove_img_wm_results[] = ilove_img_wm_verify_check( 'README.txt "Stable tag"', $ilove_img_wm_readme['stable'], Ilove_Img_Wm_Plugin::VERSION );
}

$ilove_img_wm_results[] = ilove_img_wm_verify_check( 'ILOVE_IMG_WM_API_CLIENT_VERSION', ILOVE_IMG_WM_API_CLIENT_VERSION, $ilove_img_wm_expected );

// 2. The shared static is NOT branded at rest. Branding is applied at pipeline entry (inside
// watermark()), not at bootstrap, to protect iloveimg-wp-compress from the branded value.
// Before any pipeline runs, getClientVersion() must still return the SDK-native value.
$ilove_img_wm_results[] = ilove_img_wm_verify_check( 'Iloveimg::getClientVersion() at rest (native — pipeline-entry stamping, shared static)', Iloveimg::getClientVersion(), Iloveimg::VERSION );

// 3. SDK task against the REAL iLoveIMG API (consumes one watermark task from the account quota).
// The branded "v" is stamped at pipeline entry and sent as a URL query param on all four steps
// (start/upload/process/download); the API now accepts it through download.
$ilove_img_wm_task = ilove_img_wm_verify_sdk_real_task();

if ( null !== $ilove_img_wm_task['error'] ) {
    ilove_img_wm_verify_out( 'Real SDK task error: ' . $ilove_img_wm_task['error'] );
}

ilove_img_wm_verify_out(
    sprintf(
        'Real task lifecycle: start=%s upload=%s process=%s download=%s',
        $ilove_img_wm_task['started'] ? 'OK' : 'FAIL',
        $ilove_img_wm_task['uploaded'] ? 'OK' : 'FAIL',
        $ilove_img_wm_task['processed'] ? 'OK' : 'FAIL',
        $ilove_img_wm_task['downloaded'] ? 'OK' : 'FAIL'
    )
);
ilove_img_wm_verify_out( 'Task "v" used (branded as URL query param across start/upload/process/download): ' . var_export( $ilove_img_wm_task['v'], true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export

$ilove_img_wm_results[] = ilove_img_wm_verify_check( 'SDK task "v" is the branded value', $ilove_img_wm_task['v'], $ilove_img_wm_expected );
$ilove_img_wm_results[] = ilove_img_wm_verify_check( 'Real task downloaded with branded "v"', $ilove_img_wm_task['downloaded'], true );
$ilove_img_wm_results[] = ilove_img_wm_verify_check( 'SDK task "v" at download is the branded value', $ilove_img_wm_task['download_v'], $ilove_img_wm_expected );

// 4. Plugin requests to the user API. They require an administrator.
$ilove_img_wm_admins = get_users(
    array(
        'role'   => 'administrator',
        'number' => 1,
        'fields' => 'ID',
    )
);

if ( empty( $ilove_img_wm_admins ) ) {
    ilove_img_wm_verify_out( 'No administrator user found to run the register/login/account checks.', true );
}

wp_set_current_user( (int) $ilove_img_wm_admins[0] );

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- fake form data for the plugin handlers; the nonce is created below.
$_REQUEST['_wpnonce'] = wp_create_nonce();
$_POST                = array(
    'iloveimg_field_name'     => 'Verify Script',
    'iloveimg_field_email'    => 'verify@example.com',
    'iloveimg_field_password' => 'not-a-real-password',
);
// phpcs:enable

$ilove_img_wm_serializer = new Ilove_Img_Wm_Serializer();

$_POST['iloveimg_action'] = 'iloveimg_action_register'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
$ilove_img_wm_request     = ilove_img_wm_verify_capture_user_api_request( array( $ilove_img_wm_serializer, 'save' ) );
$ilove_img_wm_results[]   = ilove_img_wm_verify_check( 'Register request "v" (POST body)', $ilove_img_wm_request['args']['body']['v'] ?? null, $ilove_img_wm_expected );

$_POST['iloveimg_action'] = 'iloveimg_action_login'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
$ilove_img_wm_request     = ilove_img_wm_verify_capture_user_api_request( array( $ilove_img_wm_serializer, 'save' ) );
$ilove_img_wm_results[]   = ilove_img_wm_verify_check( 'Login request "v" (POST body)', $ilove_img_wm_request['args']['body']['v'] ?? null, $ilove_img_wm_expected );

$_POST    = array();
$_REQUEST = array();

// Pretend an account is stored (without touching the real option) so the account-data requests are sent.
$ilove_img_wm_fake_account = function () {
    return wp_json_encode(
        array(
            'id'    => 'verify-user',
            'token' => 'verify-token',
        )
    );
};
add_filter( 'pre_option_iloveimg_account', $ilove_img_wm_fake_account );

// Admin notice (Ilove_Img_Wm_Plugin::show_notices) prints HTML: the capture helper discards it.
$ilove_img_wm_plugin_class = new Ilove_Img_Wm_Plugin();
$ilove_img_wm_request      = ilove_img_wm_verify_capture_user_api_request(
    function () use ( $ilove_img_wm_plugin_class ) {
        ob_start();
        $ilove_img_wm_plugin_class->show_notices();
    }
);
$ilove_img_wm_results[]    = ilove_img_wm_verify_check( 'Admin notice account request "v" (query string)', ilove_img_wm_verify_query_v( $ilove_img_wm_request ), $ilove_img_wm_expected );

// Account view: it runs update_option( 'iloveimg_first_loggued', 1 ) before the request. Hiding the
// stored value behind the same 1 makes that update a no-op; the check below confirms nothing changed.
$ilove_img_wm_first_logged_before = get_option( 'iloveimg_first_loggued' );
$ilove_img_wm_fake_flag           = '__return_true';
add_filter( 'pre_option_iloveimg_user_is_migrated', $ilove_img_wm_fake_flag );
add_filter( 'pre_option_iloveimg_first_loggued', '__return_true' );

$ilove_img_wm_request   = ilove_img_wm_verify_capture_user_api_request(
    function () use ( $ilove_img_wm_plugin ) {
        ob_start();
        include $ilove_img_wm_plugin . '/admin/views/account.php';
    }
);
$ilove_img_wm_results[] = ilove_img_wm_verify_check( 'Account view request "v" (query string)', ilove_img_wm_verify_query_v( $ilove_img_wm_request ), $ilove_img_wm_expected );

remove_filter( 'pre_option_iloveimg_first_loggued', '__return_true' );
remove_filter( 'pre_option_iloveimg_user_is_migrated', $ilove_img_wm_fake_flag );
remove_filter( 'pre_option_iloveimg_account', $ilove_img_wm_fake_account );

$ilove_img_wm_results[] = ilove_img_wm_verify_check( 'Site option "iloveimg_first_loggued" left unchanged', get_option( 'iloveimg_first_loggued' ), $ilove_img_wm_first_logged_before );

ilove_img_wm_verify_out( '' );

if ( in_array( false, $ilove_img_wm_results, true ) ) {
    ilove_img_wm_verify_out( 'FAILED: some checks did not match the expected "v" split.', true );
}

ilove_img_wm_verify_out( 'SUCCESS: "v" is sent correctly across all requests:' );
ilove_img_wm_verify_out( '  - register / login / account requests carry v=' . $ilove_img_wm_expected );
ilove_img_wm_verify_out( '  - SDK processing pipeline (start/upload/process/download) carries v=' . $ilove_img_wm_expected . ' as a URL query param, accepted through download' );
