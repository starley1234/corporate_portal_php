<?php defined('SYSPATH') or die('No direct script access.'); ?>
<script>
(function () {
    'use strict';
    var form = document.getElementById('prx451-form-el');
    if (!form) return;
    var button = form.querySelector('[type="submit"]');
    var input = document.getElementById('prx451-file');
    var error = document.getElementById('prx451-file-error');
    var maxBytes = Number(form.dataset.maxBytes);
    var size = new Intl.NumberFormat('ru', { maximumFractionDigits: 1 });

    function formatSize(bytes) {
        if (bytes < 1048576) return size.format(bytes / 1024) + ' КиБ';
        return size.format(bytes / 1048576) + ' МиБ';
    }

    // Подсказка до отправки; лимит и кодировку всё равно проверяет сервер.
    function checkFile() {
        if (!input || !error) return;
        var file = input.files && input.files[0];
        var message = '';
        if (file && !file.size) message = 'Файл пуст. Выберите другой.';
        else if (file && maxBytes > 0 && file.size > maxBytes) message = 'Файл больше ' + formatSize(maxBytes) + '. Разделите его на части.';
        input.setCustomValidity(message);
        if (message) input.setAttribute('aria-invalid', 'true');
        else input.removeAttribute('aria-invalid');
        error.hidden = !message;
        error.textContent = message;
    }
    if (input) input.addEventListener('change', checkFile);

    form.addEventListener('submit', function (event) {
        if (event.defaultPrevented || form.dataset.busy === '1') { event.preventDefault(); return; }
        form.dataset.busy = '1';
        if (window.PRX) window.PRX.run(button, true);
        else button.disabled = true;
    });
    // Back/forward cache не должен оставлять форму заблокированной.
    window.addEventListener('pageshow', function () {
        delete form.dataset.busy;
        if (window.PRX) window.PRX.run(button, false);
        else button.disabled = false;
        checkFile();
    });

    var json = document.getElementById('prx451-json');
    var download = document.getElementById('prx451-download');
    if (download && json) download.addEventListener('click', function () {
        var url = URL.createObjectURL(new Blob([json.textContent], {type: 'application/json;charset=utf-8'}));
        var link = document.createElement('a');
        link.href = url; link.download = 'data-detection.json';
        document.body.appendChild(link); link.click(); link.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
    });
    var feedback = document.getElementById('prx451-feedback');
    if (feedback) { feedback.focus(); feedback.scrollIntoView({block: 'start', behavior: 'smooth'}); }
})();
</script>
