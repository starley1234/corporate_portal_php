/* UI-only: submission/authentication and job ownership stay server-side. */
(function () {
    'use strict';
    var form = document.querySelector('[data-prx304-submit]');
    var radios = document.querySelectorAll('input[name="source_mode"]');
    var textPanel = document.querySelector('[data-prx304-text-panel]');
    var filePanel = document.querySelector('[data-prx304-file-panel]');
    function setMode(mode) {
        var useFile = mode === 'file';
        radios.forEach(function (radio) {
            if (radio.parentElement) radio.parentElement.classList.toggle('is-on', radio.checked);
        });
        if (textPanel) textPanel.hidden = useFile;
        if (filePanel) filePanel.hidden = !useFile;
        var text = document.getElementById('prx304-source-text');
        var file = document.getElementById('prx304-file');
        if (text) text.required = !useFile;
        if (file) file.required = useFile;
    }
    radios.forEach(function (radio) {
        radio.addEventListener('change', function () { if (radio.checked) setMode(radio.value); });
    });
    var selectedMode = document.querySelector('input[name="source_mode"]:checked');
    if (selectedMode) setMode(selectedMode.value);
    if (form) {
        var submitting = false;
        form.addEventListener('submit', function (event) {
            if (submitting) { event.preventDefault(); return; }
            submitting = true;
            var button = form.querySelector('[type="submit"]');
            if (window.PRX) window.PRX.run(button, true);
            else if (button) button.disabled = true;
        });
        window.addEventListener('pageshow', function () {
            submitting = false;
            var button = form.querySelector('[type="submit"]');
            if (window.PRX) window.PRX.run(button, false);
            else if (button) button.disabled = false;
        });
    }
    if (document.querySelector('[data-prx304-pending]')) {
        window.setTimeout(function () { window.location.reload(); }, 2500);
    }
})();
