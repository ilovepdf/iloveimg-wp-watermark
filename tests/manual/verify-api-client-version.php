<?php
/**
 * Manual check: every request to the iLoveIMG API must carry the "v" parameter with
 * ILOVE_IMG_WM_API_CLIENT_VERSION (e.g. "iloveimg-wp-watermark.3.0.0").
 *
 * Usage, from the WordPress root (e.g. Local's "Open site shell"), with the plugin active:
 *
 *     wp eval-file wp-content/plugins/iloveimg-wp-watermark/tests/manual/verify-api-client-version.php
 *
 * It never calls the real API and does not change site data:
 * - SDK task: the SDK start server is pointed to a throwaway PHP built-in server on 127.0.0.1
 *   that records the request. This same file acts as that server's router.
 * - Register, login, admin notice and account view: a pre_http_request filter records the outgoing
 *   request and aborts it, before the plugin stores anything or redirects. Cached/stored values are
 *   hidden with pre_option_* filters, never deleted or modified.
 *
 * Not exercised: the real Ilove_Img_Wm_Process::watermark() code path. The plugin re-sets the SDK
 * client version right before each watermark task (the sibling plugin iloveimg-wp-compress shares the
 * static Iloveimg class and overwrites it), but running watermark() takes a queue lock, writes
 * postmeta/options and rewrites image files, so it cannot run here without changing site data.
 * Instead this script (1) simulates the sibling overwrite and shows the SDK then sends the wrong "v",
 * (2) re-sets the version exactly as Process does and checks the SDK sends the right one, and
 * (3) checks in the Process source that the re-set call precedes "new WatermarkImageTask(".
 *
 * Exits with code 1 if any check fails.
 *
 * @package Ilove_Img_Wm
 */

// Router mode: running inside the PHP built-in server started by the checks below.
if ( 'cli-server' === PHP_SAPI ) {
    $ilove_img_wm_log = getenv( 'ILOVE_IMG_WM_VERIFY_LOG' );

    if ( $ilove_img_wm_log ) {
        $ilove_img_wm_entry = array(
            'uri'  => $_SERVER['REQUEST_URI'] ?? '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            'body' => (string) file_get_contents( 'php://input' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        );
        file_put_contents( $ilove_img_wm_log, json_encode( $ilove_img_wm_entry ) . "\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions
    }

    header( 'Content-Type: application/json' );
    echo json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
        array(
            'server' => '127.0.0.1',
            'task'   => 'verify-task',
        )
    );
    return;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    exit( 'Run this file with: wp eval-file <path>' . PHP_EOL );
}

use Ilove_Img_Wm\Ilove_Img_Wm_Plugin;
use Ilove_Img_Wm\Ilove_Img_Wm_Serializer;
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
 * Sends an SDK task start request to a local recording server and returns the "v" it carried.
 *
 * @return string|null The "v" value, or null if the request was not recorded.
 */
function ilove_img_wm_verify_sdk_start_request() {
    $log          = (string) tempnam( get_temp_dir(), 'ilove-img-wm-verify' );
    $port         = wp_rand( 20000, 40000 );
    $start_server = Iloveimg::getStartServer();

    $server = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- throwaway local server for the check.
        array( PHP_BINARY, '-S', '127.0.0.1:' . $port, __FILE__ ),
        array(
            1 => array( 'file', '/dev/null', 'w' ),
            2 => array( 'file', '/dev/null', 'w' ),
        ),
        $pipes,
        null,
        array( 'ILOVE_IMG_WM_VERIFY_LOG' => $log )
    );

    if ( ! is_resource( $server ) ) {
        ilove_img_wm_verify_out( 'Could not start the local PHP server.', true );
    }

    try {
        // Wait up to ~5s for the server to accept connections.
        for ( $i = 0; $i < 50; $i++ ) {
            $socket = @fsockopen( '127.0.0.1', $port ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fsockopen
            if ( $socket ) {
                fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                break;
            }
            usleep( 100000 );
        }

        Iloveimg::setStartServer( 'http://127.0.0.1:' . $port );

        // Dummy keys: the request only reaches the local server.
        new WatermarkImageTask( 'project_public_verify', 'secret_key_verify_' . str_repeat( 'x', 32 ) );
    } catch ( Exception $e ) {
        ilove_img_wm_verify_out( 'SDK start request failed: ' . $e->getMessage() );
    } finally {
        Iloveimg::setStartServer( $start_server );
        proc_terminate( $server );
        proc_close( $server );
    }

    $lines = file( $log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
    wp_delete_file( $log );

    if ( empty( $lines ) ) {
        return null;
    }

    $entry = json_decode( $lines[0], true );
    parse_str( $entry['body'], $body );

    return isset( $body['v'] ) ? (string) $body['v'] : null;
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

// 2. SDK patch applied and client version set (without the patch, getClientVersion() does not exist).
$ilove_img_wm_results[] = ilove_img_wm_verify_check( 'Iloveimg::getClientVersion()', Iloveimg::getClientVersion(), $ilove_img_wm_expected );

// 3. SDK task request on the wire.
$ilove_img_wm_results[] = ilove_img_wm_verify_check( 'SDK task start request "v"', ilove_img_wm_verify_sdk_start_request(), $ilove_img_wm_expected );

// 4. The sibling plugin (iloveimg-wp-compress) shares the static SDK class: simulate its overwrite,
// then re-set the version the way Ilove_Img_Wm_Process::watermark() does before each task.
Iloveimg::setClientVersion( 'some-other-plugin.0.0.0' );
$ilove_img_wm_results[] = ilove_img_wm_verify_check( 'SDK "v" after a sibling plugin overwrites it (shows why the re-set is needed)', ilove_img_wm_verify_sdk_start_request(), 'some-other-plugin.0.0.0' );

Iloveimg::setClientVersion( ILOVE_IMG_WM_API_CLIENT_VERSION );
$ilove_img_wm_results[] = ilove_img_wm_verify_check( 'SDK "v" after re-setting ILOVE_IMG_WM_API_CLIENT_VERSION', ilove_img_wm_verify_sdk_start_request(), $ilove_img_wm_expected );

$ilove_img_wm_process   = (string) file_get_contents( $ilove_img_wm_plugin . '/admin/Ilove_Img_Wm_Process.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$ilove_img_wm_reset_pos = strpos( $ilove_img_wm_process, 'Iloveimg::setClientVersion( ILOVE_IMG_WM_API_CLIENT_VERSION );' );
$ilove_img_wm_task_pos  = strpos( $ilove_img_wm_process, 'new WatermarkImageTask(' );
$ilove_img_wm_results[] = ilove_img_wm_verify_check( 'Process source re-sets the client version before "new WatermarkImageTask("', false !== $ilove_img_wm_reset_pos && false !== $ilove_img_wm_task_pos && $ilove_img_wm_reset_pos < $ilove_img_wm_task_pos, true );

ilove_img_wm_verify_out( '[SKIP] Ilove_Img_Wm_Process::watermark() is not run (it writes postmeta/options and image files); see the file header.' );

// 5. Plugin requests to the user API. They require an administrator.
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
    ilove_img_wm_verify_out( 'FAILED: some requests do not carry the expected "v" parameter.', true );
}

ilove_img_wm_verify_out( 'SUCCESS: all requests carry v=' . $ilove_img_wm_expected );
