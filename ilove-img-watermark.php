<?php
/**
 * ILoveIMG Watermark
 *
 * @link              https://iloveimg.com/
 * @since             1.0.1
 * @package           iloveimgwatermark
 *
 * @wordpress-plugin
 * Plugin Name:       iLoveIMG Watermark
 * Plugin URI:        https://iloveapi.com/
 * Description:       Protect your images with automatic, easy-to-use watermarking.
 * Version:           3.0.0
 * Requires at least: 6.1
 * Requires PHP:      8.3
 * Author:            iLoveIMG
 * Author URI:        https://iloveimg.com/
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       iloveimg-watermark
 * Domain Path:       /languages
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

// vendor/ is git-ignored (built by CI/composer); without it nothing can load, so show an
// admin notice instead of a fatal error.
if ( ! file_exists( plugin_dir_path( __FILE__ ) . 'vendor/autoload.php' ) ) {
    add_action(
        'admin_notices',
        static function () {
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                wp_kses_post(
                    sprintf(
                        /* translators: %s: command to run in the plugin directory. */
                        __( 'iLoveIMG Watermark: the Composer dependencies are missing. Run %s in the plugin directory, then deactivate and reactivate the plugin.', 'iloveimg-watermark' ),
                        '<code>composer install</code>'
                    )
                )
            );
        }
    );
    return;
}

require_once plugin_dir_path( __FILE__ ) . 'vendor/autoload.php';

if ( ini_get( 'max_execution_time' ) < 300 ) {
    set_time_limit( 300 );
}

$ilove_img_wm_upload_path = wp_upload_dir();

define( 'ILOVE_IMG_WM_REGISTER_URL', 'https://api.ilovepdf.com/v1/user' );
define( 'ILOVE_IMG_WM_LOGIN_URL', 'https://api.ilovepdf.com/v1/user/login' );
define( 'ILOVE_IMG_WM_USER_URL', 'https://api.ilovepdf.com/v1/user' );
define( 'ILOVE_IMG_WM_NUM_MAX_FILES', 3 );
define( 'ILOVE_IMG_WM_PROCESS_TIMEOUT', 300 );
define( 'ILOVE_IMG_WM_COMPRESS_DB_VERSION', '1.0' );
define( 'ILOVE_IMG_WM_BACKUP_SCHEMA', 2 );
define( 'ILOVE_IMG_WM_UPLOAD_FOLDER', $ilove_img_wm_upload_path['basedir'] );
define( 'ILOVE_IMG_WM_BACKUP_FOLDER', $ilove_img_wm_upload_path['basedir'] . '/iloveimg-backup/' );
define( 'ILOVE_IMG_WM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ILOVE_IMG_WM_FONTS_DIR', plugin_dir_path( __FILE__ ) . 'admin/fonts/' );

// Cross-plugin coordination: integer version of the cooperation contract.
// Both plugins check defined('ILOVE_IMG_*_HANDOFF_VERSION') before cooperating.
define( 'ILOVE_IMG_WM_HANDOFF_VERSION', 1 );

// Bounded retry schedule for status=3 watermark jobs (attempt 1-3).
define( 'ILOVE_IMG_WM_RETRY_MAX', 3 );
define( 'ILOVE_IMG_WM_RETRY_DELAY_1', 60 );   // seconds before attempt 1.
define( 'ILOVE_IMG_WM_RETRY_DELAY_2', 180 );  // seconds before attempt 2.
define( 'ILOVE_IMG_WM_RETRY_DELAY_3', 300 );  // seconds before attempt 3.

// TTL for the per-file processing notice transient (~15 min to outlast the async gap).
define( 'ILOVE_IMG_WM_NOTICE_TTL', 900 );

use Ilove_Img_Wm\Ilove_Img_Wm_Plugin;
use Ilove_Img_Wm\Ilove_Img_Wm_Resources;
use Ilove_Img_Wm\Ilove_Img_Wm_Serializer;
use Ilove_Img_Wm\Ilove_Img_Wm_Submenu;
use Ilove_Img_Wm\Ilove_Img_Wm_Submenu_Page;
use Ilove_Img_Wm\Ilove_Img_Wm_I18n;

// Client identifier for the "v" parameter, reported ONLY on the register/login/account requests
// (see Ilove_Img_Wm_Serializer and the account views), which the iLoveIMG API accepts.
// Ilove_Img_Wm_Plugin::VERSION is the single source of truth.
define( 'ILOVE_IMG_WM_API_CLIENT_VERSION', 'iloveimg-wp-watermark.' . Ilove_Img_Wm_Plugin::VERSION );

// setClientVersion() is called at the top of Ilove_Img_Wm_Process::watermark() so the
// branded string is set immediately before each pipeline run. This guards against the
// shared Iloveimg\Iloveimg class being overwritten by iloveimg-wp-compress in the same request.

/**
 * Initialize admin settings
 *
 * This function runs when plugins are loaded in WordPress.
 */
function ilove_img_wm_custom_admin_settings() {

    $serializer = new Ilove_Img_Wm_Serializer();
    $serializer->init();

    $plugin = new Ilove_Img_Wm_Submenu( new Ilove_Img_Wm_Submenu_Page() );
    $plugin->init();

    $i18 = new Ilove_Img_Wm_I18n();
    $i18->init();
}
add_action( 'plugins_loaded', 'ilove_img_wm_custom_admin_settings' );

/**
 * Add links on WordPress admin
 *
 * This function adds links to the plugin's settings and bulk optimization pages in the WordPress admin dashboard.
 *
 * @param array $links An array of existing plugin action links.
 * @return array An array with the added plugin action links.
 */
function ilove_img_wm_add_plugin_page_settings_link( $links ) {

	$links[] = '<a href="' .
		admin_url( 'admin.php?page=iloveimg-watermark-admin-page' ) .
		'">' . _x( 'Settings', 'button', 'iloveimg-watermark' ) . '</a>';

    $links[] = '<a href="' .
        admin_url( 'upload.php?page=iloveimg-media-watermark-page' ) .
        '">' . _x( 'Bulk Watermark', 'button', 'iloveimg-watermark' ) . '</a>';

	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'ilove_img_wm_add_plugin_page_settings_link' );

/**
 * Add Options to watermark page admin settings
 *
 * This function is executed when the plugin is activated. It performs the following tasks:
 * 1. Adds an option to store the plugin's database version.
 * 2. Sets default options for watermarking if they don't already exist in the WordPress options.
 */
function ilove_img_wm_activate() {
    Ilove_Img_Wm_Resources::update_option( 'ilove_img_wm_db_version', ILOVE_IMG_WM_COMPRESS_DB_VERSION, true );

    if ( ! file_exists( ILOVE_IMG_WM_BACKUP_FOLDER ) ) {
        wp_mkdir_p( ILOVE_IMG_WM_BACKUP_FOLDER );
    }

    if ( ! get_option( 'iloveimg_options_watermark' ) ) {

        $iloveimg_thumbnails = array( 'full', 'thumbnail', 'medium', 'medium_large', 'large' );

        if ( ! extension_loaded( 'gd' ) ) {
            $iloveimg_thumbnails = array( 'full' );
        }

        Ilove_Img_Wm_Resources::update_option(
            'iloveimg_options_watermark',
            wp_json_encode(
                array(
					'iloveimg_field_type'        => 'text',
					'iloveimg_field_text_family' => 'Arial',
					'iloveimg_field_text_color'  => '#000000',
					'iloveimg_field_text'        => 'Sample',
					'iloveimg_field_scale'       => 33,
					'iloveimg_field_opacity'     => 100,
					'iloveimg_field_rotation'    => 0,
					'iloveimg_field_position'    => 1,
					'iloveimg_field_sizes'       => $iloveimg_thumbnails,
					'iloveimg_field_backup'      => 'on',
                )
            ),
            true
        );
    } else {
        $old_data = get_option( 'iloveimg_options_watermark' );

        if ( is_serialized( $old_data ) ) {
            $old_data_serialize = unserialize( get_option( 'iloveimg_options_watermark' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
            Ilove_Img_Wm_Resources::update_option( 'iloveimg_options_watermark', wp_json_encode( $old_data_serialize ), true );
        } else {
            $iloveimg_options_watermark = json_decode( $old_data, true );

            $iloveimg_options_updated = false;

            if ( ! array_key_exists( 'iloveimg_field_text_family', $iloveimg_options_watermark ) ) {
                $iloveimg_options_watermark['iloveimg_field_text_family'] = 'Arial';
                $iloveimg_options_updated                                 = true;
            }

            // Back-fill the colour: it was never seeded, so the settings form could save it empty.
            if ( empty( $iloveimg_options_watermark['iloveimg_field_text_color'] ) ) {
                $iloveimg_options_watermark['iloveimg_field_text_color'] = '#000000';
                $iloveimg_options_updated                                = true;
            }

            if ( $iloveimg_options_updated ) {
                Ilove_Img_Wm_Resources::update_option( 'iloveimg_options_watermark', wp_json_encode( $iloveimg_options_watermark ), true );
            }
        }
    }
}
register_activation_hook( __FILE__, 'ilove_img_wm_activate' );

/**
 * Clean up scheduled cron events on deactivation.
 */
function ilove_img_wm_deactivate() {
    wp_clear_scheduled_hook( 'iloveimg_wm_auto_retry' );
}
register_deactivation_hook( __FILE__, 'ilove_img_wm_deactivate' );

new Ilove_Img_Wm_Plugin();
