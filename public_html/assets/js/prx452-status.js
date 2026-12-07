/* UI-only: владелец задания и выполнение — на сервере. */
(function () {
    'use strict';
    var submitting = false;
    var forms = document.querySelectorAll('[data-prx452-submit]');
    forms.forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (submitting) { event.preventDefault(); return; }
            submitting = true;
            var button = form.querySelector('[type="submit"]');
            if (window.PRX) window.PRX.run(button, true);
            else button.disabled = true;
        });
    });
    window.addEventListener('pageshow', function () {
        submitting = false;
        forms.forEach(function (form) {
            var button = form.querySelector('[type="submit"]');
            if (window.PRX) window.PRX.run(button, false);
            else button.disabled = false;
        });
    });
    if (document.querySelector('[data-prx452-pending]')) {
        window.setTimeout(function () { window.location.reload(); }, 2000);
    }
})();
