<?php
/**
 * Puts the BootstrapDialog that holds a form into the modern style (public/css/people_lists.css) and adds a
 * Cancel button beside the dialog's own buttons. Render it inside the form view's ready handler.
 *
 * @var string $formId
 * @var bool   $narrow
 */
?>
(function() {
    const $modal = $('#<?= esc($formId, 'js') ?>').closest('.modal');
    $modal.addClass('pl-dialog<?= empty($narrow) ? '' : ' pl-dialog-narrow' ?>');
    if ($modal.find('.pl-cancel').length === 0) {
        $('<button type="button" class="btn pl-cancel"></button>')
            .text(<?= json_encode(lang('Datepicker.cancel')) ?>)
            .on('click', function() {
                $modal.modal('hide');
            })
            .prependTo($modal.find('.bootstrap-dialog-footer-buttons'));
    }
})();
