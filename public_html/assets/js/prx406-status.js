(() => {
    'use strict';

    const forms = document.querySelectorAll('[data-prx406-submit]');
    forms.forEach((form) => {
        form.addEventListener('submit', () => {
            const button = form.querySelector('button[type="submit"]');
            const idle = form.querySelector('[data-prx406-idle]');
            const busy = form.querySelector('[data-prx406-busy]');
            if (button) button.disabled = true;
            if (idle) idle.classList.add('hidden');
            if (busy) busy.classList.remove('hidden');
        }, { once: true });
    });

    const pending = document.querySelector('[data-prx406-pending]');
    if (!pending) return;
    const url = pending.getAttribute('data-status-url');
    if (!url || !url.startsWith('/prx406_spare_parts/status/')) return;

    const poll = async () => {
        try {
            const response = await fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            });
            if (response.status === 401 || response.status === 403 || response.status === 404) return;
            if (response.ok) {
                const payload = await response.json();
                if (payload.status === 'succeeded' || payload.status === 'failed' || payload.status === 'canceled') {
                    window.location.reload();
                    return;
                }
                const label = document.querySelector('[data-prx406-state]');
                if (label && payload.status === 'running') label.textContent = 'В обработке';
            }
        } catch (_error) {
            // Сбой сети не меняет задание; повторим опрос.
        }
        window.setTimeout(poll, 1800);
    };
    window.setTimeout(poll, 1200);
})();
