'use strict';

document.querySelectorAll('[data-profile-form]').forEach(function (form) {
    var submitting = false;
    var buttons = form.querySelectorAll('button[type="submit"]');
    function reset() {
        submitting = false;
        buttons.forEach(function (button) { button.disabled = false; });
    }
    form.addEventListener('submit', function (event) {
        if (event.defaultPrevented) return;
        if (submitting) {
            event.preventDefault();
            return;
        }
        submitting = true;
        buttons.forEach(function (button) { button.disabled = true; });
        queueMicrotask(function () { if (event.defaultPrevented) reset(); });
    });
    window.addEventListener('pageshow', reset);
});
