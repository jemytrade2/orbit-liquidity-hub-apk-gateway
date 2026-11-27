/**
 * LP E-Wallet Admin JS
 * Handles: WP Media Uploader, Add/Remove method rows, Collapse, Preset color sync
 */
jQuery(function ($) {
    'use strict';

    const presets   = window.LP_EWallet_Admin ? LP_EWallet_Admin.presets : {};
    const container = $('#lp-methods-container');
    let methodCount = container.children('.lp-method-row').length;

    /* ─── Add New Method ─────────────────────────────────── */
    $('#lp-add-method').on('click', function () {
        const template = $('#lp-method-template').html();
        if (!template) return;

        // Replace placeholder index with real unique index
        const newIndex = Date.now();
        const html = template.replace(/__INDEX__/g, newIndex);

        const $newRow = $(html);
        container.append($newRow);

        // Initialize WP Media for the new row
        initMediaUploader($newRow);
        initColorSync($newRow);

        // Scroll to the new row
        $('html, body').animate({ scrollTop: $newRow.offset().top - 100 }, 300);
        methodCount++;
    });

    /* ─── Remove Method ─────────────────────────────────── */
    container.on('click', '.lp-remove-method', function () {
        if (!confirm('Remove this payment method?')) return;
        $(this).closest('.lp-method-row').slideUp(250, function () { $(this).remove(); });
    });

    /* ─── Collapse / Expand ─────────────────────────────── */
    container.on('click', '.lp-collapse-btn, .lp-method-header', function (e) {
        // Don't collapse when clicking controls
        if ($(e.target).closest('.lp-method-controls').length) return;
        $(this).closest('.lp-method-row').toggleClass('collapsed');
    });

    /* ─── Preset Type Select → Auto-fill label & color ──── */
    container.on('change', '.lp-type-select', function () {
        const $row   = $(this).closest('.lp-method-row');
        const type   = $(this).val();
        const preset = presets[type];
        if (!preset) return;

        const $labelField = $row.find('.lp-label-field');
        if (!$labelField.val()) {
            $labelField.val(preset.label.split(' / ')[0]);
        }

        const $colorField = $row.find('.lp-color-field');
        $colorField.val(preset.color);
        $row.find('.lp-method-color-dot').css('background', preset.color);
    });

    /* ─── Label field → Update card title live ─────────── */
    container.on('input', '.lp-label-field', function () {
        const $row = $(this).closest('.lp-method-row');
        const val  = $(this).val().trim() || 'New Method';
        $row.find('.lp-method-title').text(val);
    });

    /* ─── Color field → Update dot live ─────────────────── */
    container.on('change input', '.lp-color-field', function () {
        const $row = $(this).closest('.lp-method-row');
        $row.find('.lp-method-color-dot').css('background', $(this).val());
    });

    /* ─── WP Media Uploader ─────────────────────────────── */
    function initMediaUploader($row) {
        let mediaFrame;

        $row.on('click', '.lp-upload-image-btn', function (e) {
            e.preventDefault();

            if (mediaFrame) {
                mediaFrame.open();
                return;
            }

            mediaFrame = wp.media({
                title:    LP_EWallet_Admin.upload_title,
                button:   { text: LP_EWallet_Admin.upload_btn },
                multiple: false,
                library:  { type: 'image' }
            });

            mediaFrame.on('select', function () {
                const attachment = mediaFrame.state().get('selection').first().toJSON();
                const thumbUrl   = attachment.sizes && attachment.sizes.thumbnail
                    ? attachment.sizes.thumbnail.url
                    : attachment.url;

                $row.find('.lp-image-id-field').val(attachment.id);
                $row.find('.lp-image-preview').html('<img src="' + thumbUrl + '" alt="" />');
                $row.find('.lp-remove-image-btn').attr('data-attachment-id', attachment.id).show();
            });

            mediaFrame.open();
        });

        $row.on('click', '.lp-remove-image-btn', function (e) {
            e.preventDefault();
            const attachmentId = $(this).data('attachment-id');
            const $preview     = $row.find('.lp-image-preview');

            $preview.html(
                '<span class="dashicons dashicons-format-image"></span>' +
                '<p>No image</p>'
            );
            $row.find('.lp-image-id-field').val('');
            $(this).hide();

            // Optionally delete from media library (AJAX)
            if (attachmentId) {
                $.post(LP_EWallet_Admin.ajax_url, {
                    action:        'lp_delete_ewallet_image',
                    attachment_id: attachmentId,
                    nonce:         LP_EWallet_Admin.nonce
                });
            }
        });
    }

    function initColorSync($row) {
        $row.find('.lp-color-field').on('change input', function () {
            $row.find('.lp-method-color-dot').css('background', $(this).val());
        });
    }

    /* ─── Initialize existing rows ──────────────────────── */
    container.children('.lp-method-row').each(function () {
        initMediaUploader($(this));
        initColorSync($(this));
    });
});
