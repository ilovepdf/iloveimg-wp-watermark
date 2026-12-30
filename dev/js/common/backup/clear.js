import { _x } from '@wordpress/i18n';
import { createDialogComponent, showAdminNotice } from '../../components';

/**
 * Initialize clear backup functionality
 */
export const initClearBackup = () => {
    jQuery('.iloveimg_page_iloveimg-watermark-admin-page #iloveimg_clear_backup').on('click', function (event) {
        event.preventDefault();

        let element = jQuery(event.currentTarget);

        const dialogComponent = createDialogComponent(
            _x('All files in the iloveimg-backup folder will be deleted. Continue?', 'dialog content', 'iloveimg-watermark'),
            _x('Warning!', 'dialog title', 'iloveimg-watermark'),
            _x('Continue', 'button dialog box', 'iloveimg-watermark')
        );

        element.parent().append(dialogComponent);

        const dialogElem = document.getElementById('iloveimg-watermark-restore-dialog');
        const btnConfirmDialog = document.getElementById('iloveimg-watermark-dialog-aceptted');
        const btnCloseDialog = document.getElementById('iloveimg-watermark-dialog-close');

        dialogElem.showModal();

        btnConfirmDialog.addEventListener('click', (e) => {
            e.preventDefault();
            element.attr('disabled', 'disabled');
            dialogElem.close();
            dialogElem.remove();

            const spinner = document.querySelector('.iloveimg-backup-spinner');
            if (spinner) {
                spinner.style.display = 'inline';
            }

            jQuery.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'ilove_img_wm_clear_backup',
                    nonce: iloveimgWatermark.nonce,
                },
                success: function (response) {
                    if (spinner) {
                        spinner.style.display = 'none';
                    }

                    const message =
                        response && response.data && typeof response.data === 'string'
                            ? response.data
                            : _x('The backup was deleted.', 'admin notice', 'iloveimg-watermark');

                    showAdminNotice(message, 'success');

                    // Disable both buttons and zero the size span in place (no reload).
                    document.getElementById('iloveimg_restore_all')?.setAttribute('disabled', 'disabled');
                    document.getElementById('iloveimg_clear_backup')?.setAttribute('disabled', 'disabled');

                    const sizeSpan = document.getElementById('iloveimg-backup-folder-size');
                    if (sizeSpan) {
                        const text = sizeSpan.textContent;
                        const colonIndex = text.indexOf(':');
                        if (colonIndex !== -1) {
                            sizeSpan.textContent = text.substring(0, colonIndex + 1) + ' 0 MB';
                        }
                    }
                },
                error: function (jqXHR) {
                    if (spinner) {
                        spinner.style.display = 'none';
                    }
                    element.removeAttr('disabled');
                    const data = jqXHR.responseJSON && jqXHR.responseJSON.data;
                    const message =
                        typeof data === 'string' && data !== ''
                            ? data
                            : _x('The backup could not be deleted. Please try again.', 'error message', 'iloveimg-watermark');
                    showAdminNotice(message, 'error');
                },
            });
        });

        btnCloseDialog.addEventListener('click', (e) => {
            e.preventDefault();
            dialogElem.close();
            dialogElem.remove();
        });
    });
};
