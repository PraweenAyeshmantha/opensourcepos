$(function () {
    const modal = $('#christmas-greeting');
    const key = modal.data('preference');
    let hidden = false;
    try { hidden = localStorage.getItem(key) === '1'; } catch (error) { /* Storage may be disabled. */ }
    if (!hidden) {
        modal.on('hide.bs.modal', function () {
            if ($('#christmas-dismiss').prop('checked')) {
                try { localStorage.setItem(key, '1'); } catch (error) { /* The greeting will reappear if storage is unavailable. */ }
            }
        });
        modal.modal('show');
    }
});
