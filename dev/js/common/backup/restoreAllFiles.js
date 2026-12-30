import { _x, _n, sprintf } from '@wordpress/i18n';
import { createDialogComponent, showAdminNotice } from '../../components';

const getErrorMessage = (jqXHR) => {
    const data = jqXHR && jqXHR.responseJSON && jqXHR.responseJSON.data;
    if (typeof data === 'string' && data !== '') {
        return data;
    }
    return _x('The images could not be restored. Please try again.', 'error message', 'iloveimg-watermark');
};

/**
 * Restore images in batches, following the server cursor until it reports done.
 * Spinner stays visible across all batches; notices and in-place updates only at terminal done.
 */
const restoreBatches = (element, spinner) => {
    const allRestored = [];
    const allFailed = [];

    const disableBothButtons = () => {
        document.getElementById('iloveimg_restore_all')?.setAttribute('disabled', 'disabled');
        document.getElementById('iloveimg_clear_backup')?.setAttribute('disabled', 'disabled');
    };

    const zeroSizeSpan = () => {
        const sizeSpan = document.getElementById('iloveimg-backup-folder-size');
        if (sizeSpan) {
            const text = sizeSpan.textContent;
            const colonIndex = text.indexOf(':');
            if (colonIndex !== -1) {
                sizeSpan.textContent = text.substring(0, colonIndex + 1) + ' 0 MB';
            }
        }
    };

    const requestBatch = (cursor) => {
        jQuery.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'ilove_img_wm_restore_all',
                nonce: iloveimgWatermark.nonce,
                cursor: cursor,
            },
            success: function (response) {
                if (!response || !response.success || !response.data) {
                    spinner.style.display = 'none';
                    element.removeAttr('disabled');
                    showAdminNotice(getErrorMessage({ responseJSON: response }), 'error');
                    return;
                }

                if (Array.isArray(response.data.restored_files)) {
                    allRestored.push(...response.data.restored_files);
                }

                if (Array.isArray(response.data.failed)) {
                    allFailed.push(...response.data.failed);
                }

                if (!response.data.done) {
                    requestBatch(response.data.cursor);
                    return;
                }

                // Terminal: done=true
                spinner.style.display = 'none';

                if (allRestored.length > 0) {
                    const names = allRestored.map((f) => f.name).join(', ');
                    const message = sprintf(
                        /* translators: 1: number of files, 2: comma-separated file names */
                        _n(
                            '%1$d file restored: %2$s',
                            '%1$d files restored: %2$s',
                            allRestored.length,
                            'iloveimg-watermark'
                        ),
                        allRestored.length,
                        names
                    );
                    showAdminNotice(message, 'success');
                    disableBothButtons();
                    zeroSizeSpan();
                } else if (allFailed.length === 0) {
                    // No files to restore and no errors (empty backup).
                    showAdminNotice(
                        _x('No files were found to restore.', 'admin notice', 'iloveimg-watermark'),
                        'info'
                    );
                    disableBothButtons();
                    zeroSizeSpan();
                }

                allFailed.forEach((item) => {
                    const name = item.name || String(item.id);
                    showAdminNotice(name + ': ' + item.message, 'error');
                });
            },
            error: function (jqXHR) {
                spinner.style.display = 'none';
                element.removeAttr('disabled');
                showAdminNotice(getErrorMessage(jqXHR), 'error');
            },
        });
    };

    requestBatch(0);
};

/**
 * Initialize restore all files functionality
 */
export const initRestoreAllFiles = () => {
    jQuery('.iloveimg_page_iloveimg-watermark-admin-page #iloveimg_restore_all').on('click', function (event) {
        event.preventDefault();

        let element = jQuery(event.currentTarget);

        const dialogComponent = createDialogComponent(
            _x('All tool changes will be lost. Do you want to continue?', 'dialog content', 'iloveimg-watermark'),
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

            restoreBatches(element, spinner || { style: {} });
        });

        btnCloseDialog.addEventListener('click', (e) => {
            e.preventDefault();
            dialogElem.close();
            dialogElem.remove();
        });
    });
};
