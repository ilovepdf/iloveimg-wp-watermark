import { watermarkImage, statusWatermark, watermarkAll } from './watermark';
import { initClearBackup, initRestoreAllFiles, initRestoreFile } from './common/backup';
import { initWatermarkPreview, initMediaLibrary } from './watermark/preview';
import { initBulkWatermarkQueue, initDeleteResultNotice } from './bulk';

(function ($) {
    var adminpage = '';
    if (typeof window.adminpage !== 'undefined') {
        adminpage = window.adminpage;
    }
    var timesIntervals = {};

    // Initialize based on admin page
    switch (adminpage) {
        case 'upload-php':
            $(document).on('click', 'button.iloveimg-watermark', watermarkImage);

            // Check watermarking status. Per-file success notices are de-duplicated by the
            // shared `notifiedIds` Set in watermark/index.js (same mechanism the compress
            // plugin uses), so page-load pollers emit the success notice on a single
            // auto-upload without re-introducing the bulk notice-race.
            $('.iloveimg_watermarking').each(function (index, element) {
                timesIntervals['ref_' + index] = setInterval(function () {
                    statusWatermark(element, index, timesIntervals, false);
                }, 1000);
            });

            initBulkWatermarkQueue({ formId: 'posts-filter', checkboxName: 'media[]' });
            break;

        case 'media_page_iloveimg-media-watermark-page':
            $(document).on('click', 'button.iloveimg-watermark', watermarkImage);
            $(document).on('click', 'button#iloveimg_watermarkall', watermarkAll);

            // Check watermarking status. Per-file success notices are de-duplicated by the
            // shared `notifiedIds` Set in watermark/index.js (same mechanism the compress
            // plugin uses), so page-load pollers emit the success notice on a single
            // auto-upload without re-introducing the bulk notice-race.
            $('.iloveimg_watermarking').each(function (index, element) {
                timesIntervals['ref_' + index] = setInterval(function () {
                    statusWatermark(element, index, timesIntervals, false);
                }, 1000);
            });

            // Own-page bulk "Apply" queue.
            initBulkWatermarkQueue({ formId: 'images-filter', checkboxName: 'image[]' });
            initDeleteResultNotice();
            break;

        case 'post-php':
            $(document).on('click', 'button.iloveimg-watermark', watermarkImage);
            $(document).on('click', 'button#iloveimg_watermarkall', watermarkAll);

            // Check watermarking status. Per-file success notices are de-duplicated by the
            // shared `notifiedIds` Set in watermark/index.js (same mechanism the compress
            // plugin uses), so page-load pollers emit the success notice on a single
            // auto-upload without re-introducing the bulk notice-race.
            $('.iloveimg_watermarking').each(function (index, element) {
                timesIntervals['ref_' + index] = setInterval(function () {
                    statusWatermark(element, index, timesIntervals, false);
                }, 1000);
            });
            break;
    }

    // Settings page: highlight save button on change
    $('.iloveimg_settings__options-container form input').on('change', function () {
        if (!$('.iloveimg_settings__options-container form .submit button').hasClass('need_saving')) {
            setTimeout(function () {
                $('.iloveimg_settings__options-container form .submit button').addClass('need_saving');
                setTimeout(function () {
                    $('.iloveimg_settings__options-container form .submit button').removeClass('need_saving');
                }, 5000);
            }, 1000);
        }
    });

    // Initialize backup functionality
    initRestoreAllFiles();
    initClearBackup();
    initRestoreFile();

    // Initialize watermark preview and media library
    initWatermarkPreview();
    initMediaLibrary();
})(jQuery);
