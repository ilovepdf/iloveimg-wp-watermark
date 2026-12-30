<?php
use Ilove_Img_Wm\Ilove_Img_Wm_Media_List_Table;

$ilove_img_wm_list_table = new Ilove_Img_Wm_Media_List_Table();
$ilove_img_wm_list_table->prepare_items();

?>
<?php // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only counts, no action is taken. ?>
<div class="wrap iloveimg_settings" data-deleted="<?php echo esc_attr( isset( $_GET['deleted'] ) ? absint( wp_unslash( $_GET['deleted'] ) ) : 0 ); ?>" data-delete-failed="<?php echo esc_attr( isset( $_GET['delete_failed'] ) ? absint( wp_unslash( $_GET['delete_failed'] ) ) : 0 ); ?>">
<?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>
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
        <form id="images-filter" method="get">
            <input type="hidden" name="page" value="iloveimg-media-watermark-page" />
            <?php wp_nonce_field( 'iloveimg_wm_bulk_watermark_action', 'iloveimg_wm_bulk_nonce' ); ?>
            <?php $ilove_img_wm_list_table->display(); ?>
        </form>
    </div>
</div>
