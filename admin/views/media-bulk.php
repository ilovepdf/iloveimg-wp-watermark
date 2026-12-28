<?php
use Ilove_Img_Wm\Ilove_Img_Wm_Media_List_Table;

$ilove_img_wm_list_table = new Ilove_Img_Wm_Media_List_Table();
$ilove_img_wm_list_table->prepare_items();

?>
<div class="wrap iloveimg_settings">
	<img src="<?php echo esc_url( ILOVE_IMG_WM_PLUGIN_URL . 'assets/images/logo.svg' ); ?>" class="logo" />
	<div class="iloveimg_settings__overview">
        <?php require_once 'overview.php'; ?>
        <?php if ( $ilove_img_wm_list_table->pending_items ) : ?>
            <div class="iloveimg_settings__overview__watermarkAll">
                <button type="button" id="iloveimg_watermarkall" class="iloveimg-watermark-all button button-small button-primary">
                    <span><?php echo esc_html_x( 'Watermark all uploaded files', 'button', 'iloveimg-watermark' ); ?></span>
                    <div class="iloveimg-watermark-all__percent" style="width: 0%;"></div>
                </button>
            </div>
        <?php endif; ?>
    </div>

    <div class="wrap">
        <?php // phpcs:disable WordPress.Security.NonceVerification.Recommended ?>
        <?php if ( isset( $_GET['deleted'] ) && intval( $_GET['deleted'] ) > 0 ) : ?>
            <div class="notice notice-success is-dismissible">
                <p>
                    <?php
                    /* translators: %s: number of images deleted */
                    echo esc_html( sprintf( _n( '%s image deleted.', '%s images deleted.', intval( $_GET['deleted'] ), 'iloveimg-watermark' ), intval( $_GET['deleted'] ) ) );
                    ?>
                </p>
            </div>
        <?php endif; ?>
        <?php if ( isset( $_GET['delete_failed'] ) && intval( $_GET['delete_failed'] ) > 0 ) : ?>
            <div class="notice notice-error is-dismissible">
                <p>
                    <?php
                    /* translators: %s: number of images that could not be deleted */
                    echo esc_html( sprintf( _n( '%s image could not be deleted.', '%s images could not be deleted.', intval( $_GET['delete_failed'] ), 'iloveimg-watermark' ), intval( $_GET['delete_failed'] ) ) );
                    ?>
                </p>
            </div>
        <?php endif; ?>
        <?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>
        <form id="images-filter" method="get">
            <input type="hidden" name="page" value="iloveimg-media-watermark-page" />
            <?php wp_nonce_field( 'iloveimg_wm_bulk_watermark_action', 'iloveimg_wm_bulk_nonce' ); ?>
            <?php $ilove_img_wm_list_table->display(); ?>
        </form>
    </div>
</div>
